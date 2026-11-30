<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * ARIA (Sybase ASE), филиал. Основа — запросы прежней системы (UpdatePatients и UpdateBranchMoid), собранные в один:
 *   pt_inst_key, pt_key_cd = 2 (cur_value_ind = 'Y')   — ИД пациента в филиале (с приставкой);
 *   pt_inst_key, pt_key_cd = 5 (valid_entry_ind = 'Y') — связь с карточкой другой клиники. Каждое изменение связи в ARIA
 *     пишется новой строкой, поэтому берётся ПОСЛЕДНЯЯ строка по trans_log_mtstamp (как «последний Y» в прежнем
 *     updateBranchMoid); пустое значение в ней — связь снята;
 *   pt_provider: internal_ind 'E' — ответственный администратор, 'I' — врач (самая ранняя активная запись по pt_provider_id).
 * Водяной знак — наибольшее из pt.trans_log_mtstamp и mtstamp ключа связи, чтобы смена связи тоже подхватывалась.
 *
 * Даты вытаскиваются как текст «ггггммдд чч:мм:сс» (convert 112 + 108) и миллисекунды отдельно — формат по умолчанию
 * у FreeTDS нестабилен. Кодировка: по умолчанию CharsetFix::CP1252_AS_CP1251 (так читала прежняя система).
 */
final class AriaSource extends BaseSource
{
    public function __construct(callable $query, int $branchId, string $charset = CharsetFix::CP1252_AS_CP1251)
    {
        parent::__construct($query, $branchId, $charset);
    }

    /** «гггг-мм-дд чч:мм:сс[.ммм]» → тот же формат с тремя знаками; иное недопустимо. */
    private static function literalDate(string $value): string
    {
        if (!preg_match('/^(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2})(?:\.(\d{1,7}))?$/', $value, $m)) {
            throw new \InvalidArgumentException("Недопустимая дата курсора: $value");
        }

        return $m[1] . '.' . str_pad(substr($m[2] ?? '0', 0, 3), 3, '0');
    }

    /** Ключ карточки МИС: только латиница, цифры и «._-». */
    private static function literalId(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9._-]{1,64}$/', $value)) {
            throw new \InvalidArgumentException('Недопустимый ключ курсора.');
        }

        return $value;
    }

    private static function dt(string $expr): string
    {
        return "convert(varchar(8), $expr, 112) + ' ' + convert(varchar(8), $expr, 108)";
    }

    public function buildSql(?array $cursor, int $limit): array
    {
        $dlc = '(CASE WHEN k5.trans_log_mtstamp > pt.trans_log_mtstamp THEN k5.trans_log_mtstamp ELSE pt.trans_log_mtstamp END)';
        $where = '';
        if ($cursor !== null) {
            // Значения подставляются в запрос, а не передаются параметрами: ODBC-драйвер FreeTDS к Sybase ASE не справляется с
            // привязкой даты («Invalid character value for cast specification»). Формат проверяется жёстко, поэтому это безопасно.
            $d = self::literalDate((string) $cursor['dlc']);
            $id = self::literalId((string) $cursor['id']);
            $where = "WHERE ($dlc > '$d' OR ($dlc = '$d' AND pt.pt_id > '$id'))";
        }
        $provider = static function (string $kind): string {
            return "(SELECT u.userid FROM pt_provider pp, userid u
        WHERE pp.pt_id = pt.pt_id AND pp.active_entry_ind = 'Y' AND pp.internal_ind = '$kind'
          AND u.stkh_id = pp.provider_stkh_id
          AND pp.pt_provider_id = (SELECT min(x.pt_provider_id) FROM pt_provider x
                                   WHERE x.pt_id = pt.pt_id AND x.active_entry_ind = 'Y' AND x.internal_ind = '$kind'))";
        };
        $sql = 'SELECT TOP ' . (int) $limit . '
    pt.pt_id AS pt_id,
    k2.pt_key_value AS moid,
    k5.pt_key_value AS branch_moid,
    pt.trans_log_userid AS operatorid,
    ' . self::dt('pt.trans_log_tstamp') . " AS created,
    rtrim(pt.pt_last_name) + ' ' + rtrim(pt.pt_first_name) + ' ' + rtrim(pt.pt_middle_name) AS fullname,
    " . self::dt('pt.pt_dob') . " AS dob,
    pt.sex_cd AS sex,
    pt.pt_alive_ind AS alive_ind,
    pt.test_pt_ind AS test_pt_ind,
    a.city AS city,
    a.county AS county,
    a.email_address AS email_address,
    c.country_desc AS country,
    " . $provider('E') . ' AS admin,
    ' . $provider('I') . ' AS provider,
    ' . self::dt($dlc) . " AS dlc_text,
    datepart(ms, $dlc) AS dlc_ms
FROM pt
JOIN pt_inst_key k2 ON k2.pt_id = pt.pt_id AND k2.pt_key_cd = 2 AND k2.cur_value_ind = 'Y'
LEFT JOIN pt_inst_key k5 ON k5.pt_id = pt.pt_id AND k5.pt_key_cd = 5 AND k5.valid_entry_ind = 'Y'
    AND k5.trans_log_mtstamp = (SELECT max(k.trans_log_mtstamp) FROM pt_inst_key k
                                WHERE k.pt_id = pt.pt_id AND k.pt_key_cd = 5 AND k.valid_entry_ind = 'Y')
LEFT JOIN pt_address a ON a.pt_id = pt.pt_id AND a.cur_entry = 'Y'
LEFT JOIN country c ON c.country_id = a.country_id
$where
ORDER BY $dlc ASC, pt.pt_id ASC";

        return [$sql, []];
    }

    /** Те же карточки, что читает импорт: пациенты с текущим ключом MOID (pt_key_cd = 2). */
    public function countSql(): string
    {
        return "SELECT count(distinct pt.pt_id) AS cnt FROM pt JOIN pt_inst_key k2 ON k2.pt_id = pt.pt_id AND k2.pt_key_cd = 2 AND k2.cur_value_ind = 'Y'";
    }

    /** Дата изменения «гггг-мм-дд чч:мм:сс.ммм» из текста и миллисекунд запроса. */
    private function dlcOf(array $row): string
    {
        $dlcText = $this->raw($row, 'dlc_text');
        $time = $dlcText === null ? null : $this->timestamp($dlcText);
        if ($time === null) {
            throw new \RuntimeException('ARIA: не разобрать дату изменения «' . ($dlcText ?? '') . '».');
        }
        $ms = max(0, min(999, (int) ($row['dlc_ms'] ?? 0)));

        return date('Y-m-d H:i:s', $time) . '.' . str_pad((string) $ms, 3, '0', STR_PAD_LEFT);
    }

    /** Пользователи: таблица userid (userid — ключ в карточках пациентов, dsp_name — имя, login_userid — доменный логин, stkh_id), как в прежней системе. */
    public function fetchUsers(): array
    {
        $users = [];
        foreach (($this->query)('SELECT userid, dsp_name, stkh_id, login_userid FROM userid', []) as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $id = $this->raw($row, 'userid');
            if ($id === null || isset($users[$id])) {
                continue;
            }
            $users[$id] = new MisUserRecord($id, $this->raw($row, 'login_userid'), $this->str($row, 'dsp_name') ?? $id, $this->raw($row, 'stkh_id'));
        }

        return array_values($users);
    }

    protected function rawCursor(array $row): ?array
    {
        $id = $this->raw($row, 'pt_id');
        try {
            return $id === null ? null : ['dlc' => $this->dlcOf($row), 'id' => $id];
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function mapRow(array $row): PatientRecord
    {
        $misPtId = $this->raw($row, 'pt_id');
        $misMoid = $this->raw($row, 'moid');
        $dlcText = $this->raw($row, 'dlc_text');
        if ($misPtId === null || $misMoid === null || $dlcText === null) {
            throw new \RuntimeException('ARIA: в строке нет pt_id, ИД пациента (pt_key_cd = 2) или даты изменения.');
        }
        $dlc = $this->dlcOf($row);

        return new PatientRecord([
            'branchId' => $this->branchId,
            'misPtId' => $misPtId,
            'misMoid' => str_replace(' ', '', $misMoid),
            'branchMoid' => ($l = $this->raw($row, 'branch_moid')) === null ? null : (str_replace(' ', '', $l) ?: null),
            'fullname' => preg_replace('/\s+/u', ' ', (string) $this->str($row, 'fullname')),
            'dob' => $this->date($this->raw($row, 'dob')),
            'sex' => $this->sex($this->raw($row, 'sex')),
            'country' => $this->str($row, 'country'),
            'city' => $this->str($row, 'city'),
            'county' => $this->str($row, 'county'),
            'email' => $this->str($row, 'email_address'),
            'alive' => $this->raw($row, 'alive_ind') !== 'N',
            'isTest' => $this->raw($row, 'test_pt_ind') === 'Y',
            'profit' => null,
            'adminMisId' => $this->raw($row, 'admin'),
            'providerRef' => $this->raw($row, 'provider'),
            'operatorId' => $this->raw($row, 'operatorid'),
            'createdAt' => $this->timestamp($this->raw($row, 'created')),
            'dlc' => $dlc,
        ]);
    }
}
