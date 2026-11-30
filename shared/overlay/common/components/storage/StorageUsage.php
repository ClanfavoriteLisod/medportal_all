<?php

declare(strict_types=1);

namespace common\components\storage;

use Yii;

/**
 * Сколько записей лежит в каждом хранилище (по storage_code): архивы исследований и документы. Работает и в клинике (study_archive, patient_document),
 * и на портале (study, document): нужные таблицы определяются по схеме. Пустой код — прежнее хранилище из файла настроек.
 */
final class StorageUsage
{
    /** @return array<string,array{archives:int,documents:int}> код (или «default») => число записей */
    public static function counts(): array
    {
        $out = [];
        $db = Yii::$app->db;
        $sources = [
            ['{{%study_archive}}', 'storage_code', 'storage_key', 'archives'],
            ['{{%study}}', 'archive_storage', 'archive_key', 'archives'],
            ['{{%patient_document}}', 'storage_code', 'storage_key', 'documents'],
            ['{{%document}}', 'storage_code', 'storage_key', 'documents'],
        ];
        foreach ($sources as [$table, $codeCol, $keyCol, $kind]) {
            $schema = $db->getTableSchema($table, true);
            if ($schema === null || !isset($schema->columns[$codeCol])) {
                continue;
            }
            $rows = $db->createCommand("SELECT COALESCE(NULLIF($codeCol, ''), :d) AS code, COUNT(*) AS n FROM $table WHERE $keyCol IS NOT NULL AND $keyCol <> '' GROUP BY 1", [':d' => StorageRegistry::LEGACY])->queryAll();
            foreach ($rows as $r) {
                $c = (string) $r['code'];
                $out[$c] ??= ['archives' => 0, 'documents' => 0];
                $out[$c][$kind] += (int) $r['n'];
            }
        }

        return $out;
    }

    /** Привязать записи без хранилища (созданные до профилей) к профилю. @return int сколько записей изменено */
    public static function adopt(string $code): int
    {
        $db = Yii::$app->db;
        $n = 0;
        foreach ([['{{%study_archive}}', 'storage_code', 'storage_key'], ['{{%study}}', 'archive_storage', 'archive_key'], ['{{%patient_document}}', 'storage_code', 'storage_key'], ['{{%document}}', 'storage_code', 'storage_key']] as [$table, $codeCol, $keyCol]) {
            $schema = $db->getTableSchema($table, true);
            if ($schema === null || !isset($schema->columns[$codeCol])) {
                continue;
            }
            $n += $db->createCommand("UPDATE $table SET $codeCol = :c WHERE ($codeCol IS NULL OR $codeCol = '') AND $keyCol IS NOT NULL AND $keyCol <> ''", [':c' => $code])->execute();
        }

        return $n;
    }
}
