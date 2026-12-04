<?php

declare(strict_types=1);

namespace common\components\backup;

use common\models\BackupCopy;
use Yii;

/**
 * Работа с дампом копии: распаковать часть архива, создать временную базу (<база>_verify, <база>_restore), залить дамп клиентом mysql,
 * поменять таблицы местами одним RENAME TABLE (spec/BACKUP-UPDATE.md, 2.5). Право на временные базы пользователю приложения выдаёт установщик.
 */
final class DbLoader
{
    /** Таблицы, которые при восстановлении остаются текущими: сама заявка восстановления и список копий (иначе они «откатились» бы вместе с базой). */
    public const KEEP = ['system_job', 'backup_copy'];

    /** Распаковать одну часть копии (db.sql.gz, config.tar.gz, manifest.json) во временный каталог. @return string путь к файлу */
    public static function extract(BackupCopy $c, string $part, string $dir): string
    {
        if (!$c->localExists()) {
            throw new \RuntimeException('Файла копии нет на сервере: ' . $c->name);
        }
        BackupStore::sh('tar -xf ' . escapeshellarg((string) $c->local_path) . ' -C ' . escapeshellarg($dir) . ' ' . escapeshellarg($part));

        return $dir . '/' . $part;
    }

    /** @return array<string,mixed> manifest.json копии */
    public static function manifest(BackupCopy $c): array
    {
        $tmp = self::tmpDir();
        try {
            $m = json_decode((string) file_get_contents(self::extract($c, 'manifest.json', $tmp)), true);

            return is_array($m) ? $m : [];
        } finally {
            self::rm($tmp);
        }
    }

    public static function tmpDir(): string
    {
        $d = BackupStore::dir() . '/.tmp-' . bin2hex(random_bytes(6));
        mkdir($d, 0700, true);

        return $d;
    }

    public static function rm(string $dir): void
    {
        if ($dir !== '' && is_dir($dir)) {
            BackupStore::sh('rm -rf ' . escapeshellarg($dir));
        }
    }

    public static function quote(string $name): string
    {
        if (preg_match('/^[A-Za-z0-9_$-]{1,64}$/', $name) !== 1) {
            throw new \RuntimeException('Недопустимое имя базы или таблицы: ' . $name);
        }

        return '`' . $name . '`';
    }

    /** Создать пустую временную базу. @return string|null null — получилось, иначе причина (нет права) */
    public static function createDb(string $db): ?string
    {
        try {
            self::dropDb($db);
            Yii::$app->db->createCommand('CREATE DATABASE ' . self::quote($db) . ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci')->execute();

            return null;
        } catch (\yii\db\Exception $e) {
            return 'нет права создать базу ' . $db . ' (на сервере его выдаёт установщик; на хостинге обычно нет): ' . mb_substr((string) ($e->errorInfo[2] ?? $e->getMessage()), 0, 200);
        }
    }

    public static function dropDb(string $db): void
    {
        Yii::$app->db->createCommand('DROP DATABASE IF EXISTS ' . self::quote($db))->execute();
    }

    /** Залить db.sql.gz в базу клиентом mysql. */
    public static function load(string $gz, string $db): void
    {
        if (!BackupStore::has('mysql')) {
            throw new \RuntimeException('На сервере нет клиента mysql (apt install mariadb-client).');
        }
        $cnf = BackupStore::defaultsFile();
        try {
            BackupStore::sh('gzip -dc ' . escapeshellarg($gz) . ' | mysql --defaults-extra-file=' . escapeshellarg($cnf) . ' --default-character-set=utf8mb4 ' . escapeshellarg($db));
        } finally {
            @unlink($cnf);
        }
    }

    /** @return string[] KEEP с учётом префикса таблиц приложения */
    public static function keep(): array
    {
        $prefix = (string) Yii::$app->db->tablePrefix;

        return array_map(static fn ($t) => $prefix . $t, self::KEEP);
    }

    /** @return string[] таблицы базы (без представлений) */
    public static function tables(string $db): array
    {
        return Yii::$app->db->createCommand("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = :d AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", [':d' => $db])->queryColumn();
    }

    /** Сколько таблиц создаёт дамп (CREATE TABLE). */
    public static function dumpTables(string $gz): int
    {
        return (int) trim(BackupStore::sh('gzip -dc ' . escapeshellarg($gz) . " | grep -c '^CREATE TABLE ' || true"));
    }

    /**
     * Поменять таблицы рабочей базы на таблицы временной одним RENAME TABLE (атомарно): рабочие уходят в пустую базу $old,
     * восстановленные — в рабочую. Отдельная база для старых таблиц нужна потому, что имена внешних ключей уникальны в пределах базы
     * (старые и восстановленные таблицы в одной базе столкнулись бы). После этого $old и $restore удаляются.
     */
    public static function swap(string $live, string $restore, string $old): int
    {
        $keep = self::keep();
        $new = array_values(array_diff(self::tables($restore), $keep));
        if ($new === []) {
            throw new \RuntimeException('Во временной базе нет таблиц — менять не на что.');
        }
        if (self::tables($old) !== []) {
            throw new \RuntimeException('База ' . $old . ' для старых таблиц не пуста.');
        }
        $parts = [];
        foreach (array_diff(self::tables($live), $keep) as $t) {
            $parts[] = self::quote($live) . '.' . self::quote($t) . ' TO ' . self::quote($old) . '.' . self::quote($t);
        }
        foreach ($new as $t) {
            $parts[] = self::quote($restore) . '.' . self::quote($t) . ' TO ' . self::quote($live) . '.' . self::quote($t);
        }
        $db = Yii::$app->db;
        $db->createCommand('SET FOREIGN_KEY_CHECKS = 0')->execute();
        try {
            $db->createCommand('RENAME TABLE ' . implode(', ', $parts))->execute();
        } finally {
            $db->createCommand('SET FOREIGN_KEY_CHECKS = 1')->execute();
        }

        return count($new);
    }
}
