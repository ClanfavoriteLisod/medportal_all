<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Разведка документов в МИС Doctor Eleks (MS SQL), только чтение: где лежат документы, как связаны с пациентом и с «коммуникациями»
 * (отправка документа на почту). Используется консолью `php yii mis/doc-probe`; ничего не пишет ни в МИС, ни в нашу базу.
 *
 * Документы в базе — HTML, сжатый deflate: decode() пробует raw deflate, zlib, gzip (и с пропуском заголовков) и показывает начало текста.
 */
final class MisDocProbe
{
    /** Слова в именах таблиц, похожих на документы и коммуникации. */
    public const NAME_WORDS = ['commun', 'mail', 'doc', 'report', 'protocol', 'templ', 'html', 'blob', 'attach', 'print', 'file', 'letter', 'message', 'send', 'form', 'conclus', 'record'];

    /** @var callable function (string $sql, array $params): array */
    private $query;

    public function __construct(callable $query)
    {
        $this->query = $query;
    }

    /** @return list<array{table:string,rows:int}> таблицы с похожими именами и примерным числом строк */
    public function tables(array $words = self::NAME_WORDS): array
    {
        $like = implode(' OR ', array_map(static fn ($w) => "LOWER(t.name) LIKE '%" . preg_replace('/[^a-z0-9_]/', '', strtolower($w)) . "%'", $words));
        $rows = ($this->query)("SELECT s.name + '.' + t.name AS tbl, SUM(p.rows) AS cnt
FROM sys.tables t WITH (NOLOCK) JOIN sys.schemas s ON s.schema_id = t.schema_id
JOIN sys.partitions p WITH (NOLOCK) ON p.object_id = t.object_id AND p.index_id IN (0, 1)
WHERE $like
GROUP BY s.name, t.name ORDER BY s.name, t.name", []);

        return array_map(static fn ($r) => ['table' => (string) self::v($r, 'tbl'), 'rows' => (int) self::v($r, 'cnt')], $rows);
    }

    /** @return list<array{column:string,type:string,len:int,nullable:bool}> */
    public function columns(string $table): array
    {
        [$schema, $name] = self::split($table);
        $rows = ($this->query)('SELECT COLUMN_NAME AS col, DATA_TYPE AS typ, CHARACTER_MAXIMUM_LENGTH AS len, IS_NULLABLE AS nul
FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$schema, $name]);

        return array_map(static fn ($r) => ['column' => (string) self::v($r, 'col'), 'type' => (string) self::v($r, 'typ'), 'len' => (int) self::v($r, 'len'), 'nullable' => self::v($r, 'nul') === 'YES'], $rows);
    }

    /** @return list<array{table:string,column:string,type:string}> большие поля (binary/image/text/max/xml) во всей базе — где могут лежать документы */
    public function bigColumns(): array
    {
        $rows = ($this->query)("SELECT TABLE_SCHEMA + '.' + TABLE_NAME AS tbl, COLUMN_NAME AS col, DATA_TYPE AS typ
FROM INFORMATION_SCHEMA.COLUMNS
WHERE DATA_TYPE IN ('image', 'text', 'ntext', 'xml') OR (DATA_TYPE IN ('varbinary', 'varchar', 'nvarchar') AND CHARACTER_MAXIMUM_LENGTH = -1)
ORDER BY TABLE_SCHEMA, TABLE_NAME, COLUMN_NAME", []);

        return array_map(static fn ($r) => ['table' => (string) self::v($r, 'tbl'), 'column' => (string) self::v($r, 'col'), 'type' => (string) self::v($r, 'typ')], $rows);
    }

    /**
     * Последние строки таблицы (по первому полю с датой, иначе по первому полю), при заданном пациенте — только его,
     * если в таблице есть поле с «patient» в имени.
     *
     * @return array{rows: list<array>, filter: ?string, order: ?string}
     */
    public function sample(string $table, int $limit, ?string $patientId, ?string $where = null): array
    {
        $cols = $this->columns($table);
        if ($cols === []) {
            throw new \RuntimeException("Нет таблицы $table (или нет прав на чтение её описания).");
        }
        $patCol = null;
        $order = null;
        foreach ($cols as $c) {
            if ($patCol === null && preg_match('/patient/i', $c['column']) && in_array($c['type'], ['int', 'bigint', 'uniqueidentifier', 'varchar', 'nvarchar', 'numeric'], true)) {
                $patCol = $c['column'];
            }
            if ($order === null && in_array($c['type'], ['datetime', 'datetime2', 'smalldatetime', 'date', 'datetimeoffset'], true)) {
                $order = $c['column'];
            }
        }
        $order ??= $cols[0]['column'];
        $cond = [];
        $params = [];
        if ($patientId !== null && $patientId !== '' && $patCol !== null) {
            $cond[] = self::q($patCol) . ' = ?';
            $params[] = $patientId;
        }
        if ($where !== null && $where !== '') {
            // своё условие — только для разведки администратором с консоли; без «;» и комментариев
            if (preg_match('/;|--|\/\*/', $where)) {
                throw new \InvalidArgumentException('Условие --where без «;» и комментариев.');
            }
            $cond[] = '(' . $where . ')';
        }
        [$schema, $name] = self::split($table);
        $sql = 'SELECT TOP ' . max(1, min(100, $limit)) . ' * FROM ' . self::q($schema) . '.' . self::q($name) . ' WITH (NOLOCK)'
            . ($cond !== [] ? ' WHERE ' . implode(' AND ', $cond) : '') . ' ORDER BY ' . self::q($order) . ' DESC';

        return ['rows' => ($this->query)($sql, $params), 'filter' => $patientId !== null && $patientId !== '' ? $patCol : null, 'order' => $order];
    }

    /**
     * Значение поля для вывода: двоичное — длина, первые байты и попытка распаковать; длинный текст — начало.
     */
    public static function describe($value, int $textLen = 160): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if (is_resource($value)) {
            $value = stream_get_contents($value);
        }
        $s = (string) $value;
        if ($s === '') {
            return "''";
        }
        if (self::isBinary($s)) {
            $d = self::decode($s);

            return 'двоичное ' . strlen($s) . ' Б, начало ' . bin2hex(substr($s, 0, 8))
                . ($d !== null ? ' → распаковано (' . $d['method'] . ') ' . strlen($d['data']) . ' Б: «' . self::preview($d['data'], $textLen) . '»' : ' (не распаковалось deflate/zlib/gzip)');
        }

        return mb_strlen($s) > $textLen ? '«' . self::preview($s, $textLen) . '» … (' . mb_strlen($s) . ' зн.)' : $s;
    }

    /**
     * Распаковать: raw deflate, zlib, gzip; ещё — с пропуском первых 2/4/8 байт (свой заголовок, длина перед данными).
     *
     * @return array{method:string,data:string}|null
     */
    public static function decode(string $bin): ?array
    {
        foreach ([0, 2, 4, 8, 12] as $skip) {
            $b = substr($bin, $skip);
            foreach (['deflate' => 'gzinflate', 'zlib' => 'gzuncompress', 'gzip' => 'gzdecode'] as $label => $fn) {
                $out = @$fn($b);
                if (is_string($out) && $out !== '') {
                    return ['method' => $label . ($skip ? ' +' . $skip . ' Б' : ''), 'data' => self::toUtf8($out)];
                }
            }
        }

        return null;
    }

    /** UTF-16LE (часто у SQL Server) или cp1251 → UTF-8. */
    public static function toUtf8(string $s): string
    {
        if (str_starts_with($s, "\xFF\xFE") || (strlen($s) > 3 && $s[1] === "\0" && $s[3] === "\0")) {
            return (string) mb_convert_encoding($s, 'UTF-8', 'UTF-16LE');
        }
        if (!mb_check_encoding($s, 'UTF-8')) {
            return (string) mb_convert_encoding($s, 'UTF-8', 'Windows-1251');
        }

        return $s;
    }

    /** Текст без тегов и лишних пробелов. */
    public static function preview(string $s, int $len): string
    {
        $s = self::toUtf8($s);
        if (preg_match('/<(html|body|div|p|table|span|br)\b/i', $s)) {
            $s = (string) preg_replace('#<(script|style)\b.*?</\1>#is', ' ', $s);
            $s = html_entity_decode(strip_tags((string) preg_replace('/<br\s*\/?>|<\/p>|<\/tr>/i', ' ', $s)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }

        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $s)), 0, $len);
    }

    private static function isBinary(string $s): bool
    {
        return !mb_check_encoding($s, 'UTF-8') || preg_match('/[\x00-\x08\x0E-\x1F]/', substr($s, 0, 64)) === 1;
    }

    /** @return array{0:string,1:string} [схема, таблица] */
    private static function split(string $table): array
    {
        $parts = explode('.', $table, 2);
        if (count($parts) === 1) {
            array_unshift($parts, 'dbo');
        }
        foreach ($parts as $p) {
            if (!preg_match('/^[A-Za-z0-9_]{1,128}$/', $p)) {
                throw new \InvalidArgumentException('Имя таблицы: буквы, цифры, «_» (схема.таблица).');
            }
        }

        return [$parts[0], $parts[1]];
    }

    private static function q(string $name): string
    {
        return '[' . str_replace(']', ']]', $name) . ']';
    }

    /** Поле строки без учёта регистра ключа (драйверы по-разному отдают имена). */
    private static function v(array $row, string $key)
    {
        foreach ($row as $k => $v) {
            if (strcasecmp((string) $k, $key) === 0) {
                return $v;
            }
        }

        return null;
    }
}
