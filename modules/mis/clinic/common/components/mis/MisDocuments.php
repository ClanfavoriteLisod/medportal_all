<?php

declare(strict_types=1);

namespace common\components\mis;

use common\components\document\DocumentService;
use common\models\Branch;
use common\models\Patient;
use common\models\PatientDocument;
use common\models\PatientMisCard;
use Yii;

/**
 * Документы пациента из МИС Doctor Eleks (spec/MIS-DOCS.md), только чтение МИС.
 *
 * Откуда: dbo.DocumentHistory — привязка документа к пациенту (PatientRef, DocumentRef, история правок); dbo.Communication — отправки пациенту
 * (DocumentRef, CommunicationEmail); dbo.Document — сам документ (AndrHiddenDocumentTemplateName — название, DocumentDate): DocumentHTML (обычно NULL) или DocumentHtmlArchived — 4 байта длины (big-endian) + «GZip» в UTF-16LE + raw deflate,
 * внутри HTML в UTF-16LE.
 * «Взять в карточку»: HTML → PDF (dompdf) → документ пациента (source = mis, mis_ref = «<подразделение>:<DocumentID>»), не опубликован.
 */
final class MisDocuments
{
    /** Сколько последних документов показывать на пациента и подразделение. */
    public const LIMIT = 300;

    /**
     * Все документы пациента в МИС (по всем его карточкам Doctor Eleks), новые сверху: привязка к пациенту — dbo.DocumentHistory.PatientRef,
     * сам документ — dbo.Document; «отправлен пациенту» и адреса — dbo.Communication.
     *
     * @return array{items: list<array{branch_id:int,branch:string,doc_id:string,name:string,date:?string,sent_at:?string,emails:string[],sent:bool,forbidden:bool,status:string,author:string,template:string,taken:?int}>, errors: string[]}
     */
    public static function listFor(Patient $patient): array
    {
        $items = [];
        $errors = [];
        $taken = [];
        foreach (PatientDocument::find()->select(['id', 'mis_ref'])->where(['patient_id' => (int) $patient->id, 'deleted_at' => null])->andWhere(['not', ['mis_ref' => null]])->asArray()->all() as $d) {
            $taken[(string) $d['mis_ref']] = (int) $d['id'];
        }
        foreach (self::cards($patient) as [$card, $branch]) {
            $q = (new MisImportService())->queryFor($branch);
            try {
                $rows = $q(self::listSql(), [(int) $card->mis_pt_id]);
                $sent = [];
                $sentName = [];
                foreach ($q(self::sentSql(), [(int) $card->mis_pt_id]) as $r) {
                    $r = array_change_key_case($r, CASE_LOWER);
                    $sentName[(string) $r['doc_id']] ??= self::docName((string) ($r['descr'] ?? ''));
                    $email = trim((string) ($r['email'] ?? ''));
                    $sent[(string) $r['doc_id']] ??= [];
                    if ($email !== '' && !in_array($email, $sent[(string) $r['doc_id']], true)) {
                        $sent[(string) $r['doc_id']][] = $email;
                    }
                }
            } catch (\Throwable $e) {
                $errors[] = $branch->name . ': ' . mb_strimwidth($e->getMessage(), 0, 300, '…');
                continue;
            }
            $rows = array_map(static fn ($r) => array_change_key_case($r, CASE_LOWER), $rows);
            $tpl = self::templateNames($q, $branch, array_column($rows, 'template_id'));
            foreach ($rows as $r) {
                $doc = (string) $r['doc_id'];
                // название: шаблон документа → из отправки («Документ: …») → скрытое имя шаблона в документе → описание истории
                $name = $tpl[(string) ($r['template_id'] ?? '')] ?? '';
                foreach ([$sentName[$doc] ?? '', trim((string) ($r['tpl_name'] ?? '')), self::docName((string) ($r['descr'] ?? ''))] as $alt) {
                    if ($name === '' && $alt !== '' && $alt !== '—') {
                        $name = $alt;
                    }
                }
                $items[] = [
                    'branch_id' => (int) $branch->id, 'branch' => (string) $branch->name, 'doc_id' => $doc,
                    'name' => $name !== '' ? $name : Yii::t('medadmin', 'Документ № {id}', ['id' => $doc]),
                    'date' => self::dt($r['doc_date'] ?? null) ?? self::dt($r['created'] ?? null), 'sent_at' => self::dt($r['sent_at'] ?? null),
                    'emails' => $sent[$doc] ?? [], 'sent' => isset($sent[$doc]) || self::dt($r['sent_at'] ?? null) !== null,
                    'forbidden' => !empty($r['forbidden']), 'status' => (string) ($r['status'] ?? ''), 'author' => trim((string) ($r['author'] ?? '')),
                    'template' => (string) ($r['template_id'] ?? ''), 'taken' => $taken[$branch->id . ':' . $doc] ?? null,
                ];
            }
        }
        usort($items, static fn ($a, $b) => strcmp((string) $b['date'], (string) $a['date']) ?: ((int) $b['doc_id'] <=> (int) $a['doc_id']));

        return ['items' => $items, 'errors' => $errors];
    }

    /** Документы пациента: id из истории документов (PatientRef), данные — текущие из dbo.Document (последняя версия). */
    public static function listSql(): string
    {
        return 'SELECT TOP ' . self::LIMIT . ' d.DocumentID AS doc_id, d.DocumentDate AS doc_date, d.DocumentCreationDate AS created,
    d.AndrHiddenDocumentTemplateName AS tpl_name, d.DocumentTemplateRef AS template_id, d.DocumentUserRef AS author,
    d.DocumentSentByMailDate AS sent_at, d.DocumentStatusRef AS status, d.DocumentIsForbidden AS forbidden,
    (SELECT TOP 1 h.DocumentHistoryDesc FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.DocumentRef = d.DocumentID ORDER BY h.DocumentHistoryID DESC) AS descr
FROM dbo.Document AS d WITH (NOLOCK)
WHERE d.DocumentID IN (SELECT h.DocumentRef FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.PatientRef = ?)
ORDER BY d.DocumentID DESC';
    }

    /** Отправки документов пациенту (почта): документ → адреса. */
    public static function sentSql(): string
    {
        return 'SELECT c.DocumentRef AS doc_id, c.CommunicationEmail AS email, c.CommunicationDesc AS descr
FROM dbo.Communication AS c WITH (NOLOCK)
WHERE c.PatientRef = ? AND c.DocumentRef IS NOT NULL';
    }

    /** @var array<int, ?string> подразделение => поле названия в dbo.DocumentTemplate (null — не нашлось) */
    private static array $tplColumn = [];

    /**
     * Названия шаблонов документов: dbo.DocumentTemplate (ключ DocumentTemplateID, поле названия ищется по описанию таблицы:
     * DocumentTemplateName, иначе первое текстовое поле с «Name»). Не вышло — пусто, названия берутся из других мест.
     *
     * @param array<int|string|null> $ids
     * @return array<string,string> id шаблона => название
     */
    public static function templateNames(callable $q, Branch $branch, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if ($ids === []) {
            return [];
        }
        try {
            if (!array_key_exists((int) $branch->id, self::$tplColumn)) {
                $col = null;
                foreach ($q("SELECT COLUMN_NAME AS col FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'DocumentTemplate'
  AND DATA_TYPE IN ('varchar', 'nvarchar', 'char', 'nchar') AND COLUMN_NAME LIKE '%Name%' ORDER BY ORDINAL_POSITION", []) as $r) {
                    $c = (string) (array_change_key_case($r, CASE_LOWER)['col'] ?? '');
                    if (strcasecmp($c, 'DocumentTemplateName') === 0) {
                        $col = $c;
                        break;
                    }
                    $col ??= $c !== '' ? $c : null;
                }
                self::$tplColumn[(int) $branch->id] = $col !== null && preg_match('/^[A-Za-z0-9_]+$/', $col) ? $col : null;
            }
            $col = self::$tplColumn[(int) $branch->id];
            if ($col === null) {
                return [];
            }
            $out = [];
            foreach ($q('SELECT DocumentTemplateID AS id, [' . $col . '] AS name FROM dbo.DocumentTemplate WITH (NOLOCK) WHERE DocumentTemplateID IN (' . implode(',', $ids) . ')', []) as $r) {
                $r = array_change_key_case($r, CASE_LOWER);
                if (trim((string) ($r['name'] ?? '')) !== '') {
                    $out[(string) $r['id']] = trim((string) $r['name']);
                }
            }

            return $out;
        } catch (\Throwable $e) {
            Yii::warning('МИС ' . $branch->id . ': названия шаблонов документов: ' . $e->getMessage(), 'mis');

            return [];
        }
    }

    /** HTML документа МИС (UTF-8) с шапкой и подвалом. Документ должен принадлежать пациенту (есть запись истории документа с его PatientRef). */
    public static function html(Patient $patient, int $branchId, int $docId, bool $withParts = true): string
    {
        [$card, $branch] = self::cardFor($patient, $branchId);
        $q = (new MisImportService())->queryFor($branch);
        try {
            $q('SET TEXTSIZE 2147483647', []); // FreeTDS по умолчанию отдаёт большие поля обрезанными (64 КБ)
        } catch (\Throwable $e) {
            // не у всех драйверов SET без результата проходит через fetchAll — не страшно для маленьких документов
        }
        $rows = $q('SELECT TOP 1 d.DocumentHTML AS html, d.DocumentHtmlArchived AS archived, d.DocumentSettingXML AS setting
FROM dbo.Document AS d WITH (NOLOCK)
WHERE d.DocumentID = ? AND EXISTS (SELECT 1 FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.DocumentRef = d.DocumentID AND h.PatientRef = ?)', [$docId, (int) $card->mis_pt_id]);
        $r = array_change_key_case((array) ($rows[0] ?? []), CASE_LOWER);
        if ($r === []) {
            throw new \RuntimeException(Yii::t('medadmin', 'Документ МИС не найден у этого пациента.'));
        }
        $html = $r['html'] ?? null;
        if (is_string($html) && trim($html) !== '') {
            $body = MisDocProbe::toUtf8($html);
        } else {
            $bin = $r['archived'] ?? null;
            if (is_resource($bin)) {
                $bin = stream_get_contents($bin);
            }
            if (!is_string($bin) || $bin === '') {
                throw new \RuntimeException(Yii::t('medadmin', 'В МИС у документа нет текста.'));
            }
            $body = self::unpack($bin);
        }
        if (!$withParts) {
            return $body;
        }
        [$headerId, $footerId] = self::partIds((string) ($r['setting'] ?? ''));

        return self::assemble($body, self::part($q, 'Header', $headerId), self::part($q, 'Footer', $footerId));
    }

    /**
     * Шапка и подвал документа: из DocumentSettingXML (теги с Header/Footer и числом), иначе настройки модуля mis.doc_header_id / mis.doc_footer_id.
     *
     * @return array{0:int,1:int}
     */
    public static function partIds(string $settingXml): array
    {
        $find = static function (string $what) use ($settingXml): ?int {
            return preg_match('#<(\w*' . $what . '\w*)>\s*(\d+)\s*</\1>#i', $settingXml, $m) ? (int) $m[2] : null;
        };
        $s = Yii::$app->settings;

        return [$find('Header') ?? (int) ($s->get('mis.doc_header_id') ?? 0), $find('Footer') ?? (int) ($s->get('mis.doc_footer_id') ?? 0)];
    }

    /** Шапка или подвал из dbo.DocumentHeader / dbo.DocumentFooter → HTML с картинками внутри (data:); нет — ''. */
    private static function part(callable $q, string $kind, int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        try {
            $rows = $q('SELECT TOP 1 Document' . $kind . 'HTMLArchived AS bin FROM dbo.Document' . $kind . ' WITH (NOLOCK) WHERE Document' . $kind . 'ID = ?', [$id]);
            $bin = array_change_key_case((array) ($rows[0] ?? []), CASE_LOWER)['bin'] ?? null;
            if (is_resource($bin)) {
                $bin = stream_get_contents($bin);
            }

            return is_string($bin) && $bin !== '' ? self::unpackPart($bin) : '';
        } catch (\Throwable $e) {
            Yii::warning('МИС: ' . $kind . ' ' . $id . ': ' . $e->getMessage(), 'mis');

            return '';
        }
    }

    /**
     * Шапка/подвал МИС: `<document><html name="up_6.html">BASE64(HTML)</html><files><file name="logo.png">BASE64</file>…</files></document>`;
     * картинки в HTML указаны локальными путями МИС (`C:\…\img\logo.png`) — подставляются data: из files.
     */
    public static function unpackPart(string $bin): string
    {
        $xml = MisDocProbe::toUtf8($bin);
        if (!preg_match('#<html\b[^>]*>([^<]*)</html>#s', $xml, $m)) {
            return $xml; // уже HTML
        }
        $html = MisDocProbe::toUtf8((string) base64_decode(trim($m[1])));
        $files = [];
        if (preg_match_all('#<file\s+name="([^"]+)"\s*>([^<]*)</file>#s', $xml, $fm, PREG_SET_ORDER)) {
            foreach ($fm as $f) {
                $ext = strtolower(pathinfo($f[1], PATHINFO_EXTENSION));
                $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'bmp' => 'image/bmp'][$ext] ?? null;
                if ($mime !== null) {
                    $files[strtolower($f[1])] = 'data:' . $mime . ';base64,' . preg_replace('/\s+/', '', $f[2]);
                }
            }
        }
        // скрытые запасные варианты МИС (display: none) убираются; src по имени файла → data:
        $html = (string) preg_replace('#<div\s+style="display:\s*none"\s*>.*?</div>#is', '', $html);

        return (string) preg_replace_callback('#\bsrc="([^"]+)"#i', static function ($m) use ($files) {
            $name = strtolower(basename(str_replace('\\', '/', $m[1])));

            return isset($files[$name]) ? 'src="' . $files[$name] . '"' : 'src="#"';
        }, $html);
    }

    /** Тело + шапка (вверху первой страницы) + подвал (внизу каждой страницы, как при печати МИС). */
    public static function assemble(string $body, string $header, string $footer): string
    {
        $inner = static fn (string $h): string => preg_match('#<body[^>]*>(.*)</body>#is', $h, $m) ? $m[1] : $h;
        $head = $header !== '' ? '<div class="mis-header">' . $inner($header) . '</div>' : '';
        $foot = $footer !== '' ? '<div class="mis-footer">' . $inner($footer) . '</div>' : '';
        if ($head === '' && $foot === '') {
            return $body;
        }
        $css = '<style>.mis-footer { position: fixed; left: 0; right: 0; bottom: -4mm; } .mis-header { margin-bottom: 4px; }</style>';
        $body = stripos($body, '</head>') !== false ? str_ireplace('</head>', $css . '</head>', $body) : $css . $body;
        if (preg_match('#<body[^>]*>#i', $body, $bm, PREG_OFFSET_CAPTURE)) {
            $at = $bm[0][1] + strlen($bm[0][0]);

            return substr($body, 0, $at) . $foot . $head . substr($body, $at); // fixed-подвал — первым, чтобы dompdf повторял его на каждой странице
        }

        return $foot . $head . $body;
    }

    /**
     * DocumentHtmlArchived → HTML (UTF-8): 4 байта длины распакованного (big-endian) + «GZip» UTF-16LE + raw deflate; иначе — общие попытки разведки.
     */
    public static function unpack(string $bin): string
    {
        if (strlen($bin) > 12 && substr($bin, 4, 8) === "G\0Z\0i\0p\0") {
            $len = unpack('N', substr($bin, 0, 4))[1];
            $raw = @gzinflate(substr($bin, 12));
            if (!is_string($raw)) {
                throw new \RuntimeException(Yii::t('medadmin', 'Документ МИС не распаковался (данные обрезаны или повреждены).'));
            }
            if (strlen($raw) !== $len) {
                throw new \RuntimeException(Yii::t('medadmin', 'Документ МИС распакован не полностью ({got} из {len} байт) — данные из МИС обрезаны.', ['got' => strlen($raw), 'len' => $len]));
            }

            return MisDocProbe::toUtf8($raw);
        }
        $d = MisDocProbe::decode($bin);
        if ($d === null) {
            throw new \RuntimeException(Yii::t('medadmin', 'Документ МИС в незнакомом формате.'));
        }

        return $d['data'];
    }

    /** Безопасная для показа копия HTML: без скриптов, обработчиков событий, внешних ссылок на ресурсы. */
    public static function clean(string $html): string
    {
        $html = (string) preg_replace('#<(script|iframe|object|embed)\b.*?(</\1>|$)#is', '', $html);
        $html = (string) preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = (string) preg_replace('/\b(src|href)\s*=\s*(["\'])\s*(?:https?:|\/\/|javascript:)[^"\']*\2/i', '$1=$2#$2', $html);

        return $html;
    }

    /**
     * Взять документ МИС в карточку: PDF → документ пациента (не опубликован; опубликовать — как обычный документ).
     */
    public static function take(Patient $patient, int $branchId, int $docId, string $type, string $date, string $comment, int $userId): PatientDocument
    {
        $ref = $branchId . ':' . $docId;
        $have = PatientDocument::find()->where(['patient_id' => (int) $patient->id, 'mis_ref' => $ref, 'deleted_at' => null])->one();
        if ($have !== null) {
            throw new \RuntimeException(Yii::t('medadmin', 'Этот документ МИС уже в карточке: {file}.', ['file' => $have->filename]));
        }
        $pdf = self::pdf(self::html($patient, $branchId, $docId));
        $tmp = tempnam(sys_get_temp_dir(), 'misdoc');
        file_put_contents($tmp, $pdf);
        try {
            // имя файла — как у МИС при отправке: «Сумарно_741069_04.12.2026.pdf»
            $name = trim((string) preg_replace('/[^\p{L}\p{N}._-]+/u', '_', $comment), '_');
            $file = mb_substr($name !== '' ? $name : 'mis', 0, 80) . '_' . $docId . (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) ? '_' . date('d.m.Y', strtotime($date)) : '') . '.pdf';

            return (new DocumentService())->create($patient, ['doc_type' => $type, 'doc_date' => $date, 'comment' => $comment], $tmp,
                $file, $userId, false, ['source' => 'mis', 'mis_ref' => $ref]);
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * HTML → PDF (dompdf, A4; внешние ресурсы не загружаются), близко к тому, что МИС отправляет пациенту (EVO HTML to PDF):
     * страница ~800 px уменьшается целиком до ширины A4 (размеры шрифтов в pt переводятся в px, чтобы уменьшались вместе со вёрсткой),
     * поля 8 мм, внизу справа «Сторінка N з M».
     */
    public static function pdf(string $html): string
    {
        if (!class_exists(\Dompdf\Dompdf::class)) {
            throw new \RuntimeException(Yii::t('medadmin', 'PDF не собрать: на сервере нет библиотеки dompdf (обновите набор установки — composer).'));
        }
        $opts = new \Dompdf\Options();
        $opts->set('defaultFont', 'DejaVu Sans');
        $opts->set('isRemoteEnabled', false);
        $opts->set('isHtml5ParserEnabled', true);
        $opts->set('chroot', [sys_get_temp_dir()]);
        $opts->set('dpi', self::DPI);
        $tmp = sys_get_temp_dir() . '/dompdf-' . getmypid();
        @mkdir($tmp, 0700, true);
        $opts->set('tempDir', $tmp);
        $opts->set('fontCache', $tmp);
        $d = new \Dompdf\Dompdf($opts);
        $d->setPaper('A4', 'portrait');
        // шрифт с кириллицей (Microsoft Sans Serif/Arial из МИС у dompdf нет); переносы вместо nowrap — длинные строки не вылезают за таблицу
        $fix = '<style>@page { margin: 8mm 8mm 12mm 8mm; } * { font-family: "DejaVu Sans", sans-serif !important; }'
            . ' td, div, span { white-space: normal !important; overflow-wrap: anywhere; }'
            . ' table { table-layout: auto !important; } table.table-with-border > tbody > tr > td, table.table-with-border > tr > td { border: 1px solid rgb(105, 105, 105); }</style>';
        $html = self::widthsToCss(self::ptToPx(self::clean($html)));
        $html = stripos($html, '</head>') !== false ? str_ireplace('</head>', $fix . '</head>', $html) : $fix . $html;
        $d->loadHtml($html, 'UTF-8');
        $d->render();
        $c = $d->getCanvas();
        $font = $d->getFontMetrics()->getFont('DejaVu Sans');
        $c->page_text($c->get_width() - 100, $c->get_height() - 22, 'Сторінка {PAGE_NUM} з {PAGE_COUNT}', $font, 7, [0, 0, 0]);

        return (string) $d->output();
    }

    /** 800 px вёрстки МИС на ширину A4 за вычетом полей 8 мм (~195 мм ≈ 7,7 дюйма): 800 / 7,7 ≈ 104 dpi. */
    private const DPI = 104;

    /** width="199" у ячеек → style width: 199px (dompdf при table-layout: fixed берёт ширину из стиля, атрибут без единиц игнорирует). */
    public static function widthsToCss(string $html): string
    {
        return (string) preg_replace_callback('/<td\b([^>]*?)\swidth="(\d+)(?:px)?"([^>]*)>/i', static function ($m) {
            $attrs = $m[1] . $m[3];
            if (preg_match('/\sstyle="([^"]*)"/i', $attrs, $st)) {
                return '<td' . str_replace($st[0], ' style="width:' . $m[2] . 'px;' . $st[1] . '"', $attrs) . '>';
            }

            return '<td' . $attrs . ' style="width:' . $m[2] . 'px">';
        }, $html);
    }

    /** Размеры шрифтов и отступов в pt → px (1pt = 4/3 px; берём 1,25 — DejaVu шире шрифтов МИС): тогда они уменьшаются вместе с вёрсткой. */
    public static function ptToPx(string $html): string
    {
        return (string) preg_replace_callback('/(\d+(?:\.\d+)?)pt\b/i', static fn ($m) => rtrim(rtrim(number_format((float) $m[1] * 1.25, 2, '.', ''), '0'), '.') . 'px', $html);
    }

    /** Тип документа по названию (подсказка в окне; человек может выбрать другой): виписка, висновок, призначення, протокол/опис. */
    public static function guessType(string $name, array $types): ?string
    {
        $n = mb_strtolower($name);
        foreach (['discharge' => ['випис', 'выпис'], 'conclusion' => ['висновок', 'заключен', 'консультативн'], 'prescription' => ['призначен', 'назначен', 'рецепт'],
            'description' => ['протокол', 'опис', 'описан']] as $code => $words) {
            foreach ($words as $w) {
                if (isset($types[$code]) && str_contains($n, $w)) {
                    return $code;
                }
            }
        }

        return null;
    }

    /** «Документ: Сумарно, Користувач: Гребенюк Євгеній …» → «Сумарно». */
    public static function docName(string $desc): string
    {
        if (preg_match('/Документ:\s*(.+?)(?:,\s*Користувач:|$)/u', $desc, $m)) {
            return trim($m[1]);
        }

        return trim($desc) !== '' ? mb_strimwidth(trim($desc), 0, 120, '…') : '—';
    }

    /** @return list<array{0: PatientMisCard, 1: Branch}> карточки пациента в подразделениях с Doctor Eleks */
    private static function cards(Patient $patient): array
    {
        $out = [];
        foreach (PatientMisCard::find()->where(['patient_id' => (int) $patient->id])->all() as $c) {
            $b = Branch::findOne((int) $c->branch_id);
            if ($b !== null && $b->mis_type === 'doctorelex' && $b->hasMisSource() && ctype_digit((string) $c->mis_pt_id)) {
                $out[] = [$c, $b];
            }
        }

        return $out;
    }

    /** @return array{0: PatientMisCard, 1: Branch} */
    private static function cardFor(Patient $patient, int $branchId): array
    {
        foreach (self::cards($patient) as $cb) {
            if ((int) $cb[1]->id === $branchId) {
                return $cb;
            }
        }
        throw new \RuntimeException(Yii::t('medadmin', 'У пациента нет карточки Doctor Eleks в этом подразделении.'));
    }

    private static function dt($v): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : substr($v, 0, 16);
    }
}
