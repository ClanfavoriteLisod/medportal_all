<?php

declare(strict_types=1);

namespace common\components\backup;

use Yii;

/** Где лежат копии и как подключиться к базе для дампа (spec/BACKUP-UPDATE.md, 2.1–2.2). */
final class BackupStore
{
    /** Имя проекта на сервере: /var/www/<имя>/public → <имя>. */
    public static function projectName(): string
    {
        return basename(dirname(dirname(Yii::getAlias('@common'))));
    }

    /** Корень проекта (каталог с yii, common, frontend …). */
    public static function root(): string
    {
        return dirname(Yii::getAlias('@common'));
    }

    /** Каталог копий: настройка backup.dir, иначе /var/backups/<проект> (если можно писать), иначе /var/www/<проект>/backups. */
    public static function dir(bool $create = true): string
    {
        $set = trim((string) (Yii::$app->settings->get('backup.dir') ?? ''));
        $cands = $set !== '' ? [$set] : ['/var/backups/' . self::projectName(), dirname(self::root()) . '/backups'];
        foreach ($cands as $d) {
            $d = rtrim($d, '/');
            if (is_dir($d) && is_writable($d)) {
                return $d;
            }
            if ($create && !is_dir($d) && @mkdir($d, 0770, true)) {
                return $d;
            }
        }
        throw new \RuntimeException('Каталог резервных копий недоступен для записи: ' . implode(', ', $cands) . ' (настройка backup.dir).');
    }

    /** @return array{host:?string,port:?int,socket:?string,dbname:string,user:string,password:string} */
    public static function db(): array
    {
        $db = Yii::$app->db;
        $dsn = (string) $db->dsn;
        $p = [];
        foreach (explode(';', (string) substr($dsn, (int) strpos($dsn, ':') + 1)) as $kv) {
            [$k, $v] = array_pad(explode('=', $kv, 2), 2, '');
            $p[trim($k)] = trim($v);
        }

        return ['host' => $p['host'] ?? null, 'port' => isset($p['port']) ? (int) $p['port'] : null, 'socket' => $p['unix_socket'] ?? null, 'dbname' => (string) ($p['dbname'] ?? ''), 'user' => (string) $db->username, 'password' => (string) $db->password];
    }

    /** Временный файл параметров клиента mysql (пароль не попадает в список процессов). Удалить после использования. */
    public static function defaultsFile(): string
    {
        $c = self::db();
        $f = tempnam(sys_get_temp_dir(), 'mycnf');
        chmod($f, 0600);
        $q = static fn (string $v) => '"' . addcslashes($v, "\\\"") . '"';
        $s = "[client]\nuser=" . $q($c['user']) . "\npassword=" . $q($c['password']) . "\n";
        if ($c['socket']) {
            $s .= 'socket=' . $q($c['socket']) . "\n";
        } else {
            $s .= 'host=' . $q((string) ($c['host'] ?? 'localhost')) . "\n" . ($c['port'] ? 'port=' . $c['port'] . "\n" : '');
        }
        file_put_contents($f, $s);

        return $f;
    }

    /** Выполнить команду оболочки (bash, pipefail); вывод ошибок — в исключение. */
    public static function sh(string $cmd, ?string $cwd = null): string
    {
        $p = proc_open(['bash', '-o', 'pipefail', '-c', $cmd], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd);
        if (!is_resource($p)) {
            throw new \RuntimeException('Не удалось запустить: ' . $cmd);
        }
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $rc = proc_close($p);
        if ($rc !== 0) {
            throw new \RuntimeException(trim($err) !== '' ? trim(mb_substr($err, 0, 1000)) : 'код ' . $rc);
        }

        return (string) $out;
    }

    public static function has(string $bin): bool
    {
        return trim((string) @shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null')) !== '';
    }
}
