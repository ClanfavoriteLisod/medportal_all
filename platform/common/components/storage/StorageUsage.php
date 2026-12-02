<?php

declare(strict_types=1);

namespace common\components\storage;

use common\modules\ModuleRegistry;
use Yii;

/**
 * Сколько записей лежит в каждом хранилище (по коду хранилища в записи). Какие таблицы ссылаются на хранилища, объявляют модули
 * (AppModule::storageRefs()); таблицы, которых в этом приложении нет, пропускаются. Пустой код — прежнее хранилище из файла настроек («default»).
 */
final class StorageUsage
{
    /** @return array<int,array{table:string,code:string,key:string,label:string,adopt:bool}> */
    public static function refs(): array
    {
        $out = [];
        foreach (ModuleRegistry::all() as $m) {
            foreach ($m->storageRefs() as $r) {
                $out[] = ['table' => (string) $r['table'], 'code' => (string) $r['code'], 'key' => (string) $r['key'], 'label' => (string) $r['label'], 'adopt' => !empty($r['adopt'])];
            }
        }

        return $out;
    }

    /** @return array<string,array<string,int>> код (или «default») => [подпись => число записей] */
    public static function counts(): array
    {
        $out = [];
        $db = Yii::$app->db;
        foreach (self::refs() as $r) {
            $schema = $db->getTableSchema($r['table'], true);
            if ($schema === null || !isset($schema->columns[$r['code']], $schema->columns[$r['key']])) {
                continue;
            }
            $c = $db->quoteColumnName($r['code']);
            $k = $db->quoteColumnName($r['key']);
            $rows = $db->createCommand("SELECT COALESCE(NULLIF($c, ''), :d) AS code, COUNT(*) AS n FROM {$r['table']} WHERE $k IS NOT NULL AND $k <> '' GROUP BY 1", [':d' => StorageRegistry::LEGACY])->queryAll();
            foreach ($rows as $row) {
                $code = (string) $row['code'];
                $out[$code][$r['label']] = ($out[$code][$r['label']] ?? 0) + (int) $row['n'];
            }
        }

        return $out;
    }

    /** Всего записей в хранилище. */
    public static function total(?string $code): int
    {
        return $code === null || $code === '' ? 0 : array_sum(self::counts()[$code] ?? []);
    }

    /** Записей без хранилища (прежнее хранилище из файла), которые можно привязать к хранилищу. */
    public static function legacyAdoptable(): int
    {
        $counts = self::counts()[StorageRegistry::LEGACY] ?? [];
        $labels = array_unique(array_column(array_filter(self::refs(), static fn (array $r): bool => $r['adopt']), 'label'));

        return array_sum(array_map(static fn (string $l): int => $counts[$l] ?? 0, $labels));
    }

    /** Привязать записи без хранилища (созданные до хранилищ в backend) к хранилищу. @return int сколько записей изменено */
    public static function adopt(string $code): int
    {
        $db = Yii::$app->db;
        $n = 0;
        foreach (self::refs() as $r) {
            if (!$r['adopt']) {
                continue;
            }
            $schema = $db->getTableSchema($r['table'], true);
            if ($schema === null || !isset($schema->columns[$r['code']], $schema->columns[$r['key']])) {
                continue;
            }
            $c = $db->quoteColumnName($r['code']);
            $k = $db->quoteColumnName($r['key']);
            $n += $db->createCommand("UPDATE {$r['table']} SET $c = :c WHERE ($c IS NULL OR $c = '') AND $k IS NOT NULL AND $k <> ''", [':c' => $code])->execute();
        }

        return $n;
    }
}
