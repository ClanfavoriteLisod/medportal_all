<?php

declare(strict_types=1);

namespace common\components\misdoc;

use common\components\mis\MisDocProbe;
use common\components\mis\MisImportService;
use common\models\Branch;
use Yii;

/**
 * Документы МИС Doctor Eleks (spec/MIS-DOCS.md, «Карта связей Doctor Eleks»), только чтение.
 *
 * dbo.Document — документ (DocumentHTML обычно NULL; DocumentHtmlArchived — 4 байта длины (big-endian) + «GZip» в UTF-16LE + raw deflate, внутри HTML в UTF-16LE);
 * dbo.DocumentHistory — привязка к пациенту (PatientRef) и журнал изменений (Created, Edited, Approved, Rejected, WasSentByMail, Deleted…);
 * dbo.Communication — отправки пациенту; dbo.DocumentTemplate / DocumentTemplateVersion — шаблон, его вид (DocumentKind), папка, настройки печати и почты;
 * dbo.DocumentHeader / DocumentFooter — колонтитулы (XML: HTML в base64 + картинки).
 */
final class DoctorEleksSource implements MisDocSource
{
    /** @var callable(string, array): array */
    private $q;

    public function __construct(private Branch $branch)
    {
        $this->q = (new MisImportService())->queryFor($branch);
        try {
            ($this->q)('SET TEXTSIZE 2147483647', []); // FreeTDS по умолчанию обрезает большие поля (64 КБ)
        } catch (\Throwable $e) {
            // не у всех драйверов SET без результата проходит через fetchAll — не страшно
        }
    }

    public function branch(): Branch
    {
        return $this->branch;
    }

    private function rows(string $sql, array $params = []): array
    {
        return array_map(static fn ($r) => array_change_key_case((array) $r, CASE_LOWER), ($this->q)($sql, $params));
    }

    private function key(string $k): string
    {
        return $this->branch->id . ':' . MisDocCache::gen((int) $this->branch->id) . ':' . $k;
    }

    /** Поля документа без подзапросов (только dbo.Document по ключу). */
    private const META_LITE = 'd.DocumentID AS doc_id, d.DocumentTemplateRef AS template_id, d.DocumentTemplateVersionRef AS version_id,
    d.AndrHiddenDocumentTemplateName AS tpl_name, d.DocumentApproveStatusRef AS status, d.DocumentIsForbidden AS forbidden,
    d.DocumentDate AS doc_date, d.DocumentCreationDate AS created, d.DocumentDLC AS changed, d.DocumentUserRef AS author, d.DocumentSentByMailDate AS sent_at';

    /** + пациент (последний PatientRef журнала) и «отправлен» (дата отправки или запись в Communication): подзапросы на каждый документ. */
    private const META = self::META_LITE . ',
    (SELECT TOP 1 h.PatientRef FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.DocumentRef = d.DocumentID AND h.PatientRef IS NOT NULL ORDER BY h.DocumentHistoryID DESC) AS patient,
    CASE WHEN d.DocumentSentByMailDate IS NOT NULL OR EXISTS (SELECT 1 FROM dbo.Communication AS c WITH (NOLOCK) WHERE c.DocumentRef = d.DocumentID) THEN 1 ELSE 0 END AS sent';

    public function documents(string $misPatient, int $limit): array
    {
        $rows = $this->rows('SELECT TOP ' . max(1, min(1000, $limit)) . ' ' . self::META_LITE . '
FROM dbo.Document AS d WITH (NOLOCK)
WHERE d.DocumentID IN (SELECT h.DocumentRef FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.PatientRef = ?)
ORDER BY d.DocumentID DESC', [(int) $misPatient]);
        $sent = [];
        foreach ($this->rows('SELECT c.DocumentRef AS doc_id, c.CommunicationEmail AS email FROM dbo.Communication AS c WITH (NOLOCK)
WHERE c.PatientRef = ? AND c.DocumentRef IS NOT NULL', [(int) $misPatient]) as $r) {
            $email = trim((string) ($r['email'] ?? ''));
            $sent[(int) $r['doc_id']] ??= [];
            if ($email !== '' && !in_array($email, $sent[(int) $r['doc_id']], true)) {
                $sent[(int) $r['doc_id']][] = $email;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            $m = $this->metaRow($r);
            $m['patient'] = $misPatient; // выбраны по PatientRef журнала — пациент известен
            $m['emails'] = $sent[$m['doc_id']] ?? [];
            $m['sent'] = $m['sent'] || isset($sent[$m['doc_id']]);
            $out[] = $m;
        }

        return $out;
    }

    public function document(int $docId, ?string $misPatient = null): ?array
    {
        $sql = 'SELECT TOP 1 ' . self::META . ', d.DocumentHTML AS html, d.DocumentHtmlArchived AS archived FROM dbo.Document AS d WITH (NOLOCK) WHERE d.DocumentID = ?';
        $params = [$docId];
        if ($misPatient !== null) {
            $sql .= ' AND EXISTS (SELECT 1 FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.DocumentRef = d.DocumentID AND h.PatientRef = ?)';
            $params[] = (int) $misPatient;
        }
        $r = $this->rows($sql, $params)[0] ?? null;
        if ($r === null) {
            return null;
        }
        $m = $this->metaRow($r);
        $html = $r['html'] ?? null;
        if (is_string($html) && trim($html) !== '') {
            $m['html'] = MisDocProbe::toUtf8($html);
        } else {
            $bin = $r['archived'] ?? null;
            if (is_resource($bin)) {
                $bin = stream_get_contents($bin);
            }
            if (!is_string($bin) || $bin === '') {
                throw new \RuntimeException(Yii::t('medadmin', 'В МИС у документа нет текста.'));
            }
            $m['html'] = self::unpack($bin);
        }

        return $m;
    }

    public function meta(array $docIds, bool $full = true): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $docIds))));
        $out = [];
        foreach (array_chunk($ids, 300) as $chunk) {
            foreach ($this->rows('SELECT ' . ($full ? self::META : self::META_LITE) . ' FROM dbo.Document AS d WITH (NOLOCK) WHERE d.DocumentID IN (' . implode(',', $chunk) . ')') as $r) {
                $m = $this->metaRow($r);
                $out[$m['doc_id']] = $m;
            }
        }

        return $out;
    }

    public function changes(int $afterId, int $limit): array
    {
        return array_map(static fn ($r) => [
            'id' => (int) $r['id'], 'doc_id' => (int) $r['doc_id'], 'action' => trim((string) $r['action']),
            'patient' => isset($r['patient']) && $r['patient'] !== null && $r['patient'] !== '' ? (string) (int) $r['patient'] : null,
        ], $this->rows('SELECT TOP ' . max(1, min(5000, $limit)) . ' h.DocumentHistoryID AS id, h.DocumentRef AS doc_id, h.DocumentHistoryAction AS action, h.PatientRef AS patient
FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.DocumentHistoryID > ? AND h.DocumentRef IS NOT NULL ORDER BY h.DocumentHistoryID', [$afterId]));
    }

    public function lastChangeId(): int
    {
        return (int) (array_values($this->rows('SELECT MAX(DocumentHistoryID) AS id FROM dbo.DocumentHistory WITH (NOLOCK)')[0] ?? [0])[0] ?? 0);
    }

    public function isDeleteAction(string $action): bool
    {
        return in_array(mb_strtolower(trim($action)), ['deleted', 'delete document'], true);
    }

    public function sentDocs(array $docIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $docIds))));
        $out = [];
        foreach (array_chunk($ids, 300) as $chunk) {
            foreach ($this->rows('SELECT DISTINCT c.DocumentRef AS id FROM dbo.Communication AS c WITH (NOLOCK) WHERE c.DocumentRef IN (' . implode(',', $chunk) . ')') as $r) {
                $out[] = (int) $r['id'];
            }
        }

        return $out;
    }

    public function isSentAction(string $action): bool
    {
        return in_array(mb_strtolower(trim($action)), ['wassentbymail', 'sentbymail', 'sent by mail'], true);
    }

    public function history(int $docId): array
    {
        $cols = $this->historyColumns();
        $rows = $this->rows('SELECT TOP 300 h.DocumentHistoryID AS id, h.DocumentHistoryAction AS action'
            . ($cols['date'] !== null ? ', h.[' . $cols['date'] . '] AS at' : '') . ($cols['user'] !== null ? ', h.[' . $cols['user'] . '] AS usr' : '')
            . ' FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.DocumentRef = ? ORDER BY h.DocumentHistoryID', [$docId]);
        $out = [];
        foreach ($rows as $r) {
            $out[] = ['at' => self::dt($r['at'] ?? null, 16) ?? '', 'user' => $this->userName($r['usr'] ?? null), 'action' => trim(MisDocProbe::toUtf8((string) ($r['action'] ?? '')))];
        }

        return $out;
    }

    /** Колонки даты и пользователя в dbo.DocumentHistory (имена в разных версиях МИС разные): первая дата (кроме DLC), первая с «User». */
    private function historyColumns(): array
    {
        return MisDocCache::get($this->key('hist-cols'), function (): array {
            $date = $user = null;
            foreach ($this->rows("SELECT COLUMN_NAME AS col, DATA_TYPE AS t FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'DocumentHistory' ORDER BY ORDINAL_POSITION") as $r) {
                $c = (string) ($r['col'] ?? '');
                $t = strtolower((string) ($r['t'] ?? ''));
                if ($date === null && in_array($t, ['datetime', 'datetime2', 'smalldatetime', 'datetimeoffset'], true) && stripos($c, 'DLC') === false) {
                    $date = $c;
                }
                if ($user === null && stripos($c, 'User') !== false) {
                    $user = $c;
                }
            }

            return ['date' => $date, 'user' => $user];
        });
    }

    /** Пользователь МИС: имя из dbo.Users (по ИД или короткому имени), иначе как есть. */
    private function userName($v): string
    {
        $v = trim(MisDocProbe::toUtf8((string) $v));
        if ($v === '') {
            return '';
        }
        $users = MisDocCache::get($this->key('users'), function (): array {
            $out = [];
            try {
                // ИД, полное имя и все короткие текстовые колонки — «ключи», которыми МИС ссылается на пользователя в истории
                // (обычно ИД, у события «создан» — логин; имя колонки логина в версиях МИС разное)
                $info = $this->rows("SELECT COLUMN_NAME AS col, DATA_TYPE AS t, CHARACTER_MAXIMUM_LENGTH AS len FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'Users'");
                $keyCols = [];
                $cols = [];
                foreach ($info as $r) {
                    $c = (string) $r['col'];
                    $text = in_array(strtolower((string) $r['t']), ['varchar', 'nvarchar', 'char', 'nchar'], true) && (int) $r['len'] > 0 && (int) $r['len'] <= 256;
                    if ($text && strtolower($c) !== 'userfullname') {
                        $keyCols[] = $c;
                    }
                    if ($text || in_array(strtolower($c), ['userid', 'id'], true)) {
                        $cols[] = $c;
                    }
                }
                $keyCol = static fn (string $c): bool => in_array($c, $keyCols, true);
                if ($cols === []) {
                    return [];
                }
                foreach ($this->rows('SELECT ' . implode(', ', array_map(static fn ($c) => '[' . $c . ']', $cols)) . ' FROM dbo.Users WITH (NOLOCK)') as $r) {
                    $id = $r['userid'] ?? $r['id'] ?? null;
                    $keys = [];
                    foreach ($cols as $c) {
                        if ($keyCol($c) && ($k = trim(MisDocProbe::toUtf8((string) ($r[strtolower($c)] ?? '')))) !== '') {
                            $keys[] = $k;
                        }
                    }
                    $name = trim(MisDocProbe::toUtf8((string) ($r['userfullname'] ?? ''))) ?: (trim(MisDocProbe::toUtf8((string) ($r['username'] ?? ''))) ?: trim(MisDocProbe::toUtf8((string) ($r['usershortname'] ?? ''))));
                    if ($name === '') {
                        continue;
                    }
                    if ($id !== null && (string) $id !== '') {
                        $out['#' . $id] = $name;
                    }
                    foreach ($keys as $k) {
                        $out['@' . mb_strtolower($k)] ??= $name;
                        if (($pos = strrpos($k, '\\')) !== false) { // DOMAIN\login
                            $out['@' . mb_strtolower(substr($k, $pos + 1))] ??= $name;
                        }
                    }
                }
            } catch (\Throwable $e) {
                Yii::warning('misdoc: dbo.Users: ' . $e->getMessage(), 'misdoc');
            }

            return $out;
        });

        $short = ($pos = strrpos($v, '\\')) !== false ? substr($v, $pos + 1) : $v; // DOMAIN\login → login

        return $users['#' . $v] ?? $users['@' . mb_strtolower($v)] ?? $users['@' . mb_strtolower($short)] ?? $v;
    }

    public function templates(): array
    {
        return MisDocCache::get($this->key('templates'), function (): array {
            $col = $this->tplColumn();
            $out = [];
            foreach ($this->rows('SELECT t.DocumentTemplateID AS id, ' . ($col !== null ? '[' . $col . ']' : "''") . ' AS name, t.DocumentKindRef AS kind,
    t.DocumentTemplateFolderRef AS folder, t.DocumentTemplateCurrentVersionRef AS ver, t.DocumentTemplateCanCreateDocument AS can
FROM dbo.DocumentTemplate AS t WITH (NOLOCK)') as $r) {
                $out[(int) $r['id']] = [
                    'name' => trim(MisDocProbe::toUtf8((string) ($r['name'] ?? ''))), 'kind' => trim((string) ($r['kind'] ?? '')),
                    'folder' => trim(MisDocProbe::toUtf8((string) ($r['folder'] ?? ''))), 'version_id' => (int) ($r['ver'] ?? 0), 'can_create' => !empty($r['can']),
                ];
            }

            return $out;
        });
    }

    public function kinds(): array
    {
        return MisDocCache::get($this->key('kinds'), fn (): array => $this->dict('SELECT DocumentKindCode AS code, DocumentKindName AS name FROM dbo.DocumentKind WITH (NOLOCK)'));
    }

    public function folders(): array
    {
        return MisDocCache::get($this->key('folders'), fn (): array => $this->dict('SELECT DocumentTemplateFolderCode AS code, DocumentTemplateFolderName AS name FROM dbo.DocumentTemplateFolder WITH (NOLOCK)'));
    }

    public function statuses(): array
    {
        return MisDocCache::get($this->key('statuses'), fn (): array => $this->dict('SELECT DocumentApproveStatusCode AS code, DocumentApproveStatusName AS name FROM dbo.DocumentApproveStatus WITH (NOLOCK)'));
    }

    public function layout(int $versionId): DocLayout
    {
        $x = MisDocCache::get($this->key('layout:' . $versionId), function () use ($versionId): array {
            $r = $this->rows('SELECT CAST(v.DocumentTemplateVersionSettingXML AS nvarchar(max)) AS ver, CAST(t.DocumentTemplateSettingXML AS nvarchar(max)) AS tpl
FROM dbo.DocumentTemplateVersion AS v WITH (NOLOCK) JOIN dbo.DocumentTemplate AS t WITH (NOLOCK) ON t.DocumentTemplateID = v.DocumentTemplateRef
WHERE v.DocumentTemplateVersionID = ?', [$versionId])[0] ?? [];

            return [MisDocProbe::toUtf8((string) ($r['ver'] ?? '')), MisDocProbe::toUtf8((string) ($r['tpl'] ?? ''))];
        });

        return DocLayout::fromXml($x[0], $x[1]);
    }

    public function parts(): array
    {
        $list = $this->partList();

        return ['header' => array_map(static fn ($p) => $p['name'], $list['header']), 'footer' => array_map(static fn ($p) => $p['name'], $list['footer'])];
    }

    /** @return array{header: array<int,array{name:string,dlc:string}>, footer: array<int,array{name:string,dlc:string}>} */
    private function partList(): array
    {
        return MisDocCache::get($this->key('parts'), function (): array {
            $out = ['header' => [], 'footer' => []];
            foreach (['header' => 'Header', 'footer' => 'Footer'] as $k => $t) {
                foreach ($this->rows('SELECT Document' . $t . 'ID AS id, Document' . $t . 'Name AS name, Document' . $t . 'DLC AS dlc FROM dbo.Document' . $t . ' WITH (NOLOCK)') as $r) {
                    $out[$k][(int) $r['id']] = ['name' => trim(MisDocProbe::toUtf8((string) ($r['name'] ?? ''))) ?: '№ ' . (int) $r['id'], 'dlc' => (string) ($r['dlc'] ?? '')];
                }
            }

            return $out;
        });
    }

    public function part(string $kind, int $id): ?string
    {
        $t = ['header' => 'Header', 'footer' => 'Footer'][$kind] ?? null;
        $p = $this->partList()[$kind][$id] ?? null;
        if ($t === null || $p === null) {
            return null;
        }
        // содержимое — по ИД и дате изменения в МИС: изменили колонтитул — новый ключ
        return MisDocCache::get($this->key('part:' . $kind . ':' . $id . ':' . $p['dlc']), function () use ($t, $id): ?string {
            $bin = $this->rows('SELECT TOP 1 Document' . $t . 'HTMLArchived AS bin FROM dbo.Document' . $t . ' WITH (NOLOCK) WHERE Document' . $t . 'ID = ?', [$id])[0]['bin'] ?? null;
            if (is_resource($bin)) {
                $bin = stream_get_contents($bin);
            }

            return is_string($bin) && $bin !== '' ? self::unpackPart($bin) : null;
        });
    }

    public function nodeImage(int $nodeId): ?string
    {
        return MisDocCache::get($this->key('img:' . $nodeId), function () use ($nodeId): ?string {
            $x = $this->nodeXml($nodeId);

            return $x !== null ? self::pictureFromXml($x) : null;
        });
    }

    /** Настройки узла шаблона (XML) — для картинки и разбора. */
    public function nodeXml(int $nodeId): ?string
    {
        $x = $this->rows('SELECT TOP 1 CAST(DocumentTemplateNodeSettingXML AS nvarchar(max)) AS x FROM dbo.DocumentTemplateNode WITH (NOLOCK) WHERE DocumentTemplateNodeID = ?', [$nodeId])[0]['x'] ?? null;

        return is_string($x) ? $x : null;
    }

    /**
     * Картинка узла как data:. Всегда перекодируется через GD: JPEG из МИС (большие, 300 dpi, с EXIF) dompdf встраивал
     * битыми (серый прямоугольник), у PNG/GIF/BMP прозрачность — на белый фон. Больше 2000 px по стороне — уменьшается.
     */
    public static function pictureFromXml(string $xml): ?string
    {
        $bin = self::pictureBytes($xml);
        if ($bin === null) {
            return null;
        }
        $jpeg = str_starts_with($bin, "\xFF\xD8\xFF");
        $out = self::flatten($bin, $jpeg);

        return $out !== null ? 'data:image/' . ($jpeg ? 'jpeg' : 'png') . ';base64,' . base64_encode($out) : null;
    }

    /**
     * Байты рисунка из `<PictureXML>` настроек узла: там сериализованный .NET (SOAP) рисунок, файл — base64 в одном из текстовых узлов.
     * Берётся самый большой узел, который раскодируется в PNG/JPEG/GIF/BMP.
     */
    public static function pictureBytes(string $xml): ?string
    {
        if (preg_match('#<PictureXML>(.*)</PictureXML>#is', $xml, $m)) {
            $xml = $m[1];
        }
        if (str_contains($xml, '&lt;')) { // PictureXML мог быть экранирован
            $xml = html_entity_decode($xml, ENT_QUOTES | ENT_XML1, 'UTF-8');
        }
        preg_match_all('#>([A-Za-z0-9+/=\s]{64,})<#', $xml, $mm);
        usort($mm[1], static fn ($a, $b) => strlen($b) <=> strlen($a));
        foreach ($mm[1] as $b64) {
            $bin = base64_decode((string) preg_replace('/\s+/', '', $b64), true);
            if (is_string($bin) && (str_starts_with($bin, "\x89PNG") || str_starts_with($bin, "\xFF\xD8\xFF") || str_starts_with($bin, 'GIF8') || str_starts_with($bin, 'BM'))) {
                return $bin;
            }
        }

        return null;
    }

    /**
     * Картинка → PNG (или JPEG) без прозрачности на белом фоне (как в МИС). dompdf рисует прозрачные места рисунков с палитрой
     * и 32-битные BMP (GD теряет у них альфу) серым/чёрным.
     */
    public static function flatten(string $bin, bool $asJpeg = false): ?string
    {
        $im = str_starts_with($bin, 'BM') ? self::bmp32($bin) : null;
        $im ??= @imagecreatefromstring($bin);
        if ($im === false || $im === null) {
            return null;
        }
        $w = imagesx($im);
        $h = imagesy($im);
        $k = min(1.0, 2000 / max($w, $h));
        $nw = max(1, (int) round($w * $k));
        $nh = max(1, (int) round($h * $k));
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagealphablending($out, true);
        imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        $asJpeg ? imagejpeg($out, null, 90) : imagepng($out);

        return (string) ob_get_clean();
    }

    /** 32-битный BMP с альфа-каналом (BI_RGB/BI_BITFIELDS, BGRA); иначе null — пусть читает GD. */
    private static function bmp32(string $b): ?\GdImage
    {
        if (strlen($b) < 54) {
            return null;
        }
        $f = unpack('Voff', $b, 10);
        $i = unpack('Vsize/lw/lh/vplanes/vbpp/Vcomp', $b, 14);
        if ($i['bpp'] !== 32 || !in_array($i['comp'], [0, 3], true) || $i['w'] <= 0 || $i['h'] === 0 || $i['w'] * abs($i['h']) > 25_000_000) {
            return null;
        }
        $w = $i['w'];
        $h = abs($i['h']);
        if (strlen($b) < $f['off'] + $w * $h * 4) {
            return null;
        }
        $alpha = false;
        for ($p = $f['off'] + 3, $e = $f['off'] + $w * $h * 4; $p < $e; $p += 4) {
            if ($b[$p] !== "\0") {
                $alpha = true;
                break;
            }
        }
        if (!$alpha) {
            return null; // альфы нет (все 0) — обычный рисунок
        }
        $im = imagecreatetruecolor($w, $h);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        for ($y = 0; $y < $h; $y++) {
            $row = $i['h'] > 0 ? $h - 1 - $y : $y; // положительная высота — снизу вверх
            $o = $f['off'] + $row * $w * 4;
            for ($x = 0; $x < $w; $x++, $o += 4) {
                $a = 127 - (ord($b[$o + 3]) >> 1);
                imagesetpixel($im, $x, $y, imagecolorallocatealpha($im, ord($b[$o + 2]), ord($b[$o + 1]), ord($b[$o]), $a));
            }
        }

        return $im;
    }

    public function lastOfTemplate(int $templateId): ?array
    {
        $r = $this->rows('SELECT TOP 1 d.DocumentID AS doc_id, (SELECT TOP 1 h.PatientRef FROM dbo.DocumentHistory AS h WITH (NOLOCK) WHERE h.DocumentRef = d.DocumentID AND h.PatientRef IS NOT NULL) AS patient
FROM dbo.Document AS d WITH (NOLOCK) WHERE d.DocumentTemplateRef = ? ORDER BY d.DocumentID DESC', [$templateId])[0] ?? null;

        return $r === null ? null : ['doc_id' => (int) $r['doc_id'], 'patient' => $r['patient'] !== null ? (string) (int) $r['patient'] : null];
    }

    /** @return array<string,string> */
    private function dict(string $sql): array
    {
        $out = [];
        foreach ($this->rows($sql) as $r) {
            $out[trim((string) $r['code'])] = trim(MisDocProbe::toUtf8((string) ($r['name'] ?? ''))) ?: trim((string) $r['code']);
        }

        return $out;
    }

    private function metaRow(array $r): array
    {
        $tpl = $this->templates()[(int) ($r['template_id'] ?? 0)] ?? null;
        $title = $tpl['name'] ?? '';
        if ($title === '') {
            $title = trim(MisDocProbe::toUtf8((string) ($r['tpl_name'] ?? '')));
        }

        return [
            'doc_id' => (int) $r['doc_id'], 'title' => $title !== '' ? $title : Yii::t('medadmin', 'Документ № {id}', ['id' => (int) $r['doc_id']]),
            'template_id' => (int) ($r['template_id'] ?? 0), 'version_id' => (int) ($r['version_id'] ?? 0), 'kind' => (string) ($tpl['kind'] ?? ''),
            'folder' => (string) ($tpl['folder'] ?? ''), 'status' => trim((string) ($r['status'] ?? '')), 'forbidden' => !empty($r['forbidden']),
            'date' => self::dt($r['doc_date'] ?? null) ?? self::dt($r['created'] ?? null), 'created' => self::dt($r['created'] ?? null),
            'changed' => self::dt($r['changed'] ?? null, 19), 'author' => trim((string) ($r['author'] ?? '')), 'sent_at' => self::dt($r['sent_at'] ?? null),
            'patient' => isset($r['patient']) && $r['patient'] !== null && $r['patient'] !== '' ? (string) (int) $r['patient'] : null,
            'sent' => !empty($r['sent']) || ($r['sent_at'] ?? null) !== null,
        ];
    }

    /** Поле названия в dbo.DocumentTemplate: DocumentTemplateName, иначе первое текстовое поле с «Name»; нет — null. */
    private function tplColumn(): ?string
    {
        $col = null;
        foreach ($this->rows("SELECT COLUMN_NAME AS col FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = 'dbo' AND TABLE_NAME = 'DocumentTemplate'
  AND DATA_TYPE IN ('varchar', 'nvarchar', 'char', 'nchar') AND COLUMN_NAME LIKE '%Name%' ORDER BY ORDINAL_POSITION") as $r) {
            $c = (string) ($r['col'] ?? '');
            if (strcasecmp($c, 'DocumentTemplateName') === 0) {
                return $c;
            }
            $col ??= $c !== '' && preg_match('/^[A-Za-z0-9_]+$/', $c) ? $c : null;
        }

        return $col;
    }

    private static function dt($v, int $len = 16): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : substr($v, 0, $len);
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

    /**
     * Колонтитул МИС: `<document><html name="up_6.html">BASE64(HTML)</html><files><file name="logo.png">BASE64</file>…</files></document>`;
     * картинки в HTML — локальные пути МИС (`C:\…\img\logo.png`) → data: из files; скрытые запасные варианты (display: none) убираются.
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
        $html = (string) preg_replace('#<div\s+style="display:\s*none"\s*>.*?</div>#is', '', $html);

        return (string) preg_replace_callback('#\bsrc="([^"]+)"#i', static function ($m) use ($files) {
            $name = strtolower(basename(str_replace('\\', '/', $m[1])));

            return isset($files[$name]) ? 'src="' . $files[$name] . '"' : 'src="#"';
        }, $html);
    }
}
