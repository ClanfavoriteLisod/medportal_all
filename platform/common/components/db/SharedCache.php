<?php

declare(strict_types=1);

namespace common\components\db;

use Yii;

/** Сброс кешей, которые зависят от базы (общий кеш приложений 'sharedCache'): схема таблиц и RBAC. */
final class SharedCache
{
    public static function dropDbCaches(): void
    {
        try {
            if (Yii::$app->has('db')) {
                Yii::$app->db->getSchema()->refresh();
            }
            $auth = Yii::$app->has('authManager') ? Yii::$app->authManager : null;
            if ($auth instanceof \yii\rbac\DbManager) {
                $auth->invalidateCache();
            }
        } catch (\Throwable $e) {
            Yii::warning('Сброс кеша схемы/RBAC: ' . $e->getMessage(), __METHOD__);
        }
    }
}
