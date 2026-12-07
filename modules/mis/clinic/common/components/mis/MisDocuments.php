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
 * Откуда: dbo.Communication — отправка документа пациенту (PatientRef, DocumentRef, CommunicationEmail, CommunicationDesc «Документ: <название>, Користувач: …»),
 * dbo.Document — сам документ: DocumentHTML (обычно NULL) или DocumentHtmlArchived — 4 байта длины (big-endian) + «GZip» в UTF-16LE + raw deflate,
 * внутри HTML в UTF-16LE.
 * «Взять в карточку»: HTML → PDF (dompdf) → документ пациента (source = mis, mis_ref = «<подразделение>:<DocumentID>»), не опубликован.
 */
final class MisDocuments
{
    /** Сколько последних отправок показывать на пациента и подразделение. */
    public const LIMIT = 100;

    /**
     * Документы, отправленные пациенту из МИС (по всем его карточкам Doctor Eleks), новые сверху; повторные отправки одного документа — одной строкой.
     *
     * @return array{items: list<array{branch_id:int,branch:string,doc_id:string,name:string,date:?string,sent_at:?string,emails:string[],status:string,author:string,template:string,taken:?int}>, errors: string[]}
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
            try {
                $rows = (new MisImportService())->queryFor($branch)(self::listSql(), [(int) $card->mis_pt_id]);
            } catch (\Throwable $e) {
                $errors[] = $branch->name . ': ' . mb_strimwidth($e->getMessage(), 0, 300, '…');
                continue;
            }
            $byDoc = [];
            foreach ($rows as $r) {
                $r = array_change_key_case($r, CASE_LOWER);
                $doc = (string) $r['doc_id'];
                if (!isset($byDoc[$doc])) {
                    $ref = $branch->id . ':' . $doc;
                    $byDoc[$doc] = [
                        'branch_id' => (int) $branch->id, 'branch' => (string) $branch->name, 'doc_id' => $doc,
                        'name' => self::docName((string) ($r['descr'] ?? '')), 'date' => self::dt($r['doc_date'] ?? null), 'sent_at' => self::dt($r['sent_at'] ?? null),
                        'emails' => [], 'status' => (string) ($r['status'] ?? ''), 'author' => trim((string) ($r['author'] ?? '')),
                        'template' => (string) ($r['template_id'] ?? ''), 'taken' => $taken[$ref] ?? null,
                    ];
                }
                $email = trim((string) ($r['email'] ?? ''));
                if ($email !== '' && !in_array($email, $byDoc[$doc]['emails'], true)) {
                    $byDoc[$doc]['emails'][] = $email;
                }
            }
            array_push($items, ...array_values($byDoc));
        }
        usort($items, static fn ($a, $b) => strcmp((string) ($b['sent_at'] ?? $b['date']), (string) ($a['sent_at'] ?? $a['date'])));

        return ['items' => $items, 'errors' => $errors];
    }

    public static function listSql(): string
    {
        return 'SELECT TOP ' . self::LIMIT . ' c.CommunicationID AS comm_id, c.DocumentRef AS doc_id, c.CommunicationEmail AS email, c.CommunicationDesc AS descr,
    c.NotificationStatusRef AS status, d.DocumentCreationDate AS doc_date, COALESCE(d.DocumentSentByMailDate, d.DocumentCreationDate) AS sent_at,
    d.DocumentUserRef AS author, d.DocumentTemplateRef AS template_id
FROM dbo.Communication AS c WITH (NOLOCK)
JOIN dbo.Document AS d WITH (NOLOCK) ON d.DocumentID = c.DocumentRef
WHERE c.PatientRef = ? AND c.DocumentRef IS NOT NULL
ORDER BY c.CommunicationID DESC';
    }

    /** HTML документа МИС (UTF-8). Документ должен принадлежать пациенту (есть отправка с его PatientRef). */
    public static function html(Patient $patient, int $branchId, int $docId): string
    {
        [$card, $branch] = self::cardFor($patient, $branchId);
        $q = (new MisImportService())->queryFor($branch);
        try {
            $q('SET TEXTSIZE 2147483647', []); // FreeTDS по умолчанию отдаёт большие поля обрезанными (64 КБ)
        } catch (\Throwable $e) {
            // не у всех драйверов SET без результата проходит через fetchAll — не страшно для маленьких документов
        }
        $rows = $q('SELECT TOP 1 d.DocumentHTML AS html, d.DocumentHtmlArchived AS archived
FROM dbo.Document AS d WITH (NOLOCK)
WHERE d.DocumentID = ? AND EXISTS (SELECT 1 FROM dbo.Communication AS c WITH (NOLOCK) WHERE c.DocumentRef = d.DocumentID AND c.PatientRef = ?)', [$docId, (int) $card->mis_pt_id]);
        $r = array_change_key_case((array) ($rows[0] ?? []), CASE_LOWER);
        if ($r === []) {
            throw new \RuntimeException(Yii::t('medadmin', 'Документ МИС не найден у этого пациента.'));
        }
        $html = $r['html'] ?? null;
        if (is_string($html) && trim($html) !== '') {
            return MisDocProbe::toUtf8($html);
        }
        $bin = $r['archived'] ?? null;
        if (is_resource($bin)) {
            $bin = stream_get_contents($bin);
        }
        if (!is_string($bin) || $bin === '') {
            throw new \RuntimeException(Yii::t('medadmin', 'В МИС у документа нет текста.'));
        }

        return self::unpack($bin);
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
            $name = trim((string) preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $comment !== '' ? $comment : 'mis-' . $docId));

            return (new DocumentService())->create($patient, ['doc_type' => $type, 'doc_date' => $date, 'comment' => $comment], $tmp,
                mb_substr($name !== '' ? $name : 'mis-' . $docId, 0, 80) . '.pdf', $userId, false, ['source' => 'mis', 'mis_ref' => $ref]);
        } finally {
            @unlink($tmp);
        }
    }

    /** HTML → PDF (dompdf, A4; внешние ресурсы не загружаются). */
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
        // документы МИС свёрстаны под экран ~800 px: при 120 dpi это ~17 см — помещается на A4 с полями 12 мм
        $opts->set('dpi', 120);
        $tmp = sys_get_temp_dir() . '/dompdf-' . getmypid();
        @mkdir($tmp, 0700, true);
        $opts->set('tempDir', $tmp);
        $opts->set('fontCache', $tmp);
        $d = new \Dompdf\Dompdf($opts);
        $d->setPaper('A4', 'portrait');
        // шрифт с кириллицей для всего документа (Arial/Times из МИС у dompdf нет); white-space: nowrap из стилей МИС режет длинные строки на странице
        $fix = '<style>* { font-family: "DejaVu Sans", sans-serif !important; } td, div, span { white-space: normal !important; word-wrap: break-word; overflow-wrap: anywhere; } @page { margin: 12mm; }</style>';
        $html = self::clean($html);
        $html = stripos($html, '</head>') !== false ? str_ireplace('</head>', $fix . '</head>', $html) : $fix . $html;
        $d->loadHtml($html, 'UTF-8');
        $d->render();

        return (string) $d->output();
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
