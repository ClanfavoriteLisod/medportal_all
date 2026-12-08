<?php

namespace common\components\misdoc;

use Yii;

/**
 * Когда шаблон МИС впервые появился у нас (`misdoc_template_seen`). Первая проверка подразделения — все шаблоны «старые» (0),
 * дальше новые получают время, когда их увидели (воркер misdoc-sync, страницы backend).
 */
final class MisDocTemplateSeen
{
    /** @var array<int, array<string, int>> */
    private static array $memo = [];

    /**
     * @param array<int|string, mixed> $templates шаблоны МИС (ключ — ИД)
     * @return array<string, int> ИД шаблона → когда появился (0 — давно)
     */
    public static function track(int $branchId, array $templates): array
    {
        if (isset(self::$memo[$branchId]) && array_diff_key(array_flip(array_map('strval', array_keys($templates))), self::$memo[$branchId]) === []) {
            return self::$memo[$branchId];
        }
        $db = Yii::$app->db;
        if ($db->getTableSchema('{{%misdoc_template_seen}}') === null) {
            return [];
        }
        $seen = array_map('intval', (new \yii\db\Query())->select(['seen_at', 'template_id'])->from('{{%misdoc_template_seen}}')
            ->where(['branch_id' => $branchId])->indexBy('template_id')->column($db));
        $at = $seen === [] ? 0 : time();
        $rows = [];
        foreach (array_keys($templates) as $id) {
            if (!isset($seen[(string) $id])) {
                $seen[(string) $id] = $at;
                $rows[] = [$branchId, (string) $id, $at];
            }
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            try {
                $db->createCommand()->batchInsert('{{%misdoc_template_seen}}', ['branch_id', 'template_id', 'seen_at'], $chunk)->execute();
            } catch (\yii\db\IntegrityException) {
                // уже записал другой процесс
            }
        }

        return self::$memo[$branchId] = $seen;
    }
}
