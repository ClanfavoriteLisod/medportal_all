<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Doctor Eleks (MS SQL), главная клиника. Запрос взят из прежней системы (UpdatePatients DE); отличия:
 * дата и ключ страницы — параметры (а не подстановка в строку), постраничное чтение по (PatientDLC, PatientID).
 * Кодировка: nvarchar приходит в UTF-8 (для FreeTDS в freetds.conf: client charset = UTF-8).
 */
final class DoctorEleksSource extends BaseSource
{
    /** @var string|null SQL-тип столбца PatientDLC: datetime | smalldatetime | datetime2(n); определяется один раз запросом к схеме */
    private $dlcType;

    /**
     * Курсор страницы сравнивается с PatientDLC ТОЙ ЖЕ точности, что у столбца. Иначе округление ломает курсор: у datetime время
     * хранится тиками по 1/300 с (.21333), текстом оно читается как .213, а в datetime2(3) это меньше реального значения —
     * та же строка попадает на следующую страницу снова, и курсор не продвигается.
     */
    private function dlcType(): string
    {
        if ($this->dlcType === null) {
            $this->dlcType = 'datetime';
            try {
                $rows = ($this->query)("SELECT DATA_TYPE AS data_type, DATETIME_PRECISION AS prec FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_NAME = 'Patient' AND COLUMN_NAME = 'PatientDLC'", []);
                $r = array_change_key_case($rows[0] ?? [], CASE_LOWER);
                $type = strtolower(trim((string) ($r['data_type'] ?? '')));
                if ($type === 'datetime2') {
                    $this->dlcType = 'datetime2(' . max(0, min(7, (int) ($r['prec'] ?? 7))) . ')';
                } elseif ($type === 'smalldatetime' || $type === 'datetime') {
                    $this->dlcType = $type;
                }
            } catch (\Throwable $e) {
                // не удалось определить — остаётся datetime (самый частый тип в этой МИС)
            }
        }

        return $this->dlcType;
    }

    public function fetch(?array $cursor, int $limit): MisPage
    {
        $this->dlcType();

        return parent::fetch($cursor, $limit);
    }

    public function countSql(): string
    {
        return 'SELECT COUNT_BIG(*) AS cnt FROM dbo.Patient WITH (NOLOCK)';
    }

    public function buildSql(?array $cursor, int $limit): array
    {
        $where = '';
        $params = [];
        if ($cursor !== null) {
            $t = $this->dlcType ?? 'datetime';
            $where = "WHERE (p.PatientDLC > CONVERT($t, :dlc, 121) OR (p.PatientDLC = CONVERT($t, :dlc2, 121) AND p.PatientID > :id))";
            $params = [':dlc' => $cursor['dlc'], ':dlc2' => $cursor['dlc'], ':id' => $cursor['id']];
        }
        // Нагрузка на МИС: страница из dbo.Patient (TOP N по дате изменения) берётся ПЕРВОЙ, а платежи и категории проверяются
        // только для этих N строк через EXISTS. Прежняя форма (GROUP BY по всем Payment и PatientCategoryPatient) пересчитывала
        // агрегаты целиком на каждой странице.
        $sql = "SELECT
    CONVERT(varchar(23), p.PatientCreationDate, 121) AS created,
    CAST(p.PatientHistoryNumber AS nvarchar(45)) AS moid,
    p.PatientExternalID1 AS branch_moid,
    p.PatientCreationUser AS operatorid,
    p.PatientName AS fullname,
    CONVERT(varchar(10), p.PatientBirthDate, 120) AS dob,
    CAST(SUBSTRING(p.PatientSexRef, 1, 1) AS char(1)) AS sex,
    ad.AddressCountryName AS country,
    ad.AddressCityName AS city,
    CASE WHEN p.PatientDeceaseDate IS NULL THEN N'Y' ELSE N'N' END AS alive_ind,
    p.PatientEmail AS email_address,
    CASE WHEN EXISTS (SELECT 1 FROM dbo.PatientCategoryPatient AS pcp WITH (NOLOCK)
                      WHERE pcp.PatientRef = p.PatientID AND pcp.PatientCategoryRef IN (101, 102)) THEN N'Y' ELSE N'N' END AS test_pt_ind,
    ad.AddressAreaName AS county,
    p.PatientID AS pt_id,
    p.PatientResponsibleUserRef AS provider,
    u.UserLogin AS admin,
    CASE WHEN EXISTS (SELECT 1 FROM dbo.Payment AS pay WITH (NOLOCK) WHERE pay.PatientRef = p.PatientID) THEN 1 ELSE 0 END AS profit,
    CONVERT(varchar(27), p.PatientDLC, 121) AS dlc
FROM (
    SELECT TOP " . (int) $limit . " p.PatientID, p.PatientHistoryNumber, p.PatientExternalID1, p.PatientCreationUser, p.PatientName,
           p.PatientBirthDate, p.PatientSexRef, p.PatientDeceaseDate, p.PatientEmail, p.PatientResponsibleUserRef,
           p.PatientAddressRef, p.PatientValue10, p.PatientCreationDate, p.PatientDLC
    FROM dbo.Patient AS p WITH (NOLOCK)
    $where
    ORDER BY p.PatientDLC ASC, p.PatientID ASC
) AS p
LEFT OUTER JOIN dbo.Address AS ad WITH (NOLOCK) ON ad.AddressID = p.PatientAddressRef
LEFT OUTER JOIN dbo.Users AS u WITH (NOLOCK) ON u.UserShortName = p.PatientValue10
ORDER BY p.PatientDLC ASC, p.PatientID ASC";

        return [$sql, $params];
    }

    /**
     * Пользователи: представление dbo.vw_L_UserDBList (moid, fullName, login_userid), как в прежней системе, + полное имя из dbo.Users
     * (UserName — «Фамилия Имя Отчество»; fullName представления — это UserShortName, «Фамилия Имя»).
     * Ключ пользователя в карточках пациентов — логин (в запросе пациентов администратор берётся как Users.UserLogin).
     */
    public function fetchUsers(): array
    {
        $users = [];
        foreach (($this->query)('SELECT v.*, u.UserName AS user_name FROM dbo.vw_L_UserDBList AS v
OUTER APPLY (SELECT TOP 1 x.UserName FROM dbo.Users AS x WITH (NOLOCK) WHERE x.UserLogin = v.login_userid) AS u', []) as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            $login = $this->raw($row, 'login_userid');
            $moid = $this->raw($row, 'moid');
            $id = $login ?? $moid;
            if ($id === null || isset($users[$id])) {
                continue;
            }
            $short = $this->str($row, 'fullname');
            $users[$id] = new MisUserRecord($id, $login, $this->str($row, 'user_name') ?? $short ?? $id, $moid, $short);
        }

        return array_values($users);
    }

    protected function rawCursor(array $row): ?array
    {
        $dlc = $this->raw($row, 'dlc');
        $id = $this->raw($row, 'pt_id');

        return $dlc !== null && $id !== null ? ['dlc' => $dlc, 'id' => $id] : null;
    }

    public function mapRow(array $row): PatientRecord
    {
        $misPtId = $this->raw($row, 'pt_id');
        $misMoid = $this->raw($row, 'moid');
        $dlc = $this->raw($row, 'dlc');
        if ($misPtId === null || $misMoid === null || $dlc === null) {
            throw new \RuntimeException('Doctor Eleks: в строке нет PatientID, PatientHistoryNumber или PatientDLC.');
        }

        return new PatientRecord([
            'branchId' => $this->branchId,
            'misPtId' => $misPtId,
            'misMoid' => $misMoid,
            'branchMoid' => $this->raw($row, 'branch_moid'),
            'fullname' => (string) $this->str($row, 'fullname'),
            'dob' => $this->date($this->raw($row, 'dob')),
            'sex' => $this->sex($this->raw($row, 'sex')),
            'country' => $this->str($row, 'country'),
            'city' => $this->str($row, 'city'),
            'county' => $this->str($row, 'county'),
            'email' => $this->str($row, 'email_address'),
            'alive' => $this->raw($row, 'alive_ind') !== 'N',
            'isTest' => $this->raw($row, 'test_pt_ind') === 'Y',
            'profit' => isset($row['profit']) ? (int) $row['profit'] === 1 : null,
            'adminMisId' => $this->raw($row, 'admin'),
            'providerRef' => $this->raw($row, 'provider'),
            'operatorId' => $this->raw($row, 'operatorid'),
            'createdAt' => $this->timestamp($this->raw($row, 'created')),
            'dlc' => $dlc,
        ]);
    }
}
