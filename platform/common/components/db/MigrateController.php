<?php

declare(strict_types=1);

namespace common\components\db;

/**
 * `php yii migrate`: после команды сбрасываются кеш схемы таблиц и RBAC (общий кеш 'sharedCache'), чтобы сайт и воркеры
 * сразу видели новые столбцы и права — в том числе после миграций с «сырым» SQL, которые Yii сам не отмечает.
 */
class MigrateController extends \yii\console\controllers\MigrateController
{
    public function afterAction($action, $result)
    {
        $result = parent::afterAction($action, $result);
        SharedCache::dropDbCaches();

        return $result;
    }
}
