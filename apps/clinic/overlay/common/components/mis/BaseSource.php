<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Общее для источников: выполнение запроса через переданную функцию (в приложении — yii\db\Connection, в тестах — заглушка),
 * разбор значений. SQL строится чистыми методами, поэтому его можно проверить без МИС.
 */
abstract class BaseSource implements MisSourceInterface
{
    /** @var callable function (string $sql, array $params): array — строки результата */
    protected $query;
    /** @var int */
    protected $branchId;
    /** @var string режим CharsetFix */
    protected $charset;

    public function __construct(callable $query, int $branchId, string $charset = CharsetFix::NONE)
    {
        $this->query = $query;
        $this->branchId = $branchId;
        $this->charset = $charset;
    }

    public function branchId(): int
    {
        return $this->branchId;
    }

    /** @return array{0:string,1:array} SQL и параметры страницы */
    abstract public function buildSql(?array $cursor, int $limit): array;

    abstract public function mapRow(array $row): PatientRecord;

    /** SQL подсчёта карточек: один столбец cnt. */
    abstract public function countSql(): string;

    public function countCards(): int
    {
        $rows = ($this->query)($this->countSql(), []);
        $row = array_change_key_case((array) ($rows[0] ?? []), CASE_LOWER);
        if (!isset($row['cnt']) || !is_numeric($row['cnt'])) {
            throw new \RuntimeException('МИС не вернула число карточек.');
        }

        return (int) $row['cnt'];
    }

    public function fetch(?array $cursor, int $limit): MisPage
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('limit должен быть больше нуля.');
        }
        [$sql, $params] = $this->buildSql($cursor, $limit);
        $rows = ($this->query)($sql, $params);
        $records = [];
        $errors = [];
        $last = null;
        foreach ($rows as $row) {
            $row = array_change_key_case($row, CASE_LOWER);
            try {
                $record = $this->mapRow($row);
            } catch (\Throwable $e) {
                // одна плохая запись не должна ронять страницу: пропускаем, сообщаем, водяной знак двигаем по ней, если в строке есть дата и ключ
                $errors[] = $e->getMessage() . ' [pt_id ' . ($row['pt_id'] ?? '?') . ']';
                $last = $this->rawCursor($row) ?? $last;
                continue;
            }
            $last = ['dlc' => $record->dlc, 'id' => $record->misPtId];
            // карточка могла прийти несколькими строками (несколько адресов/ключей) — берём первую
            if (!isset($records[$record->misPtId])) {
                $records[$record->misPtId] = $record;
            }
        }

        return new MisPage(array_values($records), $last, count($rows), $errors);
    }

    /** Курсор по «сырой» строке, которую не удалось разобрать (чтобы пройти мимо неё); null — в строке нет даты или ключа. */
    protected function rawCursor(array $row): ?array
    {
        return null;
    }

    protected function str(array $row, string $key): ?string
    {
        if (!isset($row[$key])) {
            return null;
        }
        $v = CharsetFix::fix(trim((string) $row[$key]), $this->charset);

        return $v === null || $v === '' ? null : $v;
    }

    /** Значение без перекодировки (ключи, даты, коды): только trim. */
    protected function raw(array $row, string $key): ?string
    {
        if (!isset($row[$key])) {
            return null;
        }
        $v = trim(CharsetFix::scrub((string) $row[$key]));

        return $v === '' ? null : $v;
    }

    /** Дата Y-m-d из «2000-01-31», «2000-01-31 00:00:00», «20000131» или null. */
    protected function date(?string $v): ?string
    {
        if ($v === null) {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) || preg_match('/^(\d{4})(\d{2})(\d{2})/', $v, $m)) {
            return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? "$m[1]-$m[2]-$m[3]" : null;
        }

        return null;
    }

    protected function timestamp(?string $v): ?int
    {
        if ($v === null) {
            return null;
        }
        $t = strtotime(preg_replace('/^(\d{4})(\d{2})(\d{2}) /', '$1-$2-$3 ', $v));

        return $t === false ? null : $t;
    }

    protected function sex(?string $v): ?string
    {
        return $v === null ? null : strtoupper(mb_substr($v, 0, 1));
    }
}
