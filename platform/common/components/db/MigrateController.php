<?php

declare(strict_types=1);

namespace common\components\db;

/**
 * `php yii migrate`: после команды сбрасываются кеш схемы таблиц и RBAC (общий кеш 'sharedCache'), чтобы сайт и воркеры
 * сразу видели новые столбцы и права — в том числе после миграций с «сырым» SQL, которые Yii сам не отмечает.
 */
class MigrateController extends \yii\console\controllers\MigrateController
{
    /**
     * Каталоги миграций по умолчанию: приложения (@app/migrations = console/migrations) и основы (@core-pkg/console/migrations).
     * Пока основа в том же дереве, это один каталог — повтор убирается (иначе миграция выполнилась бы дважды).
     * Явный --migrationPath (например, @yii/rbac/migrations) задаётся после init() и заменяет этот список, как раньше.
     */
    public function init(): void
    {
        parent::init();
        if ((array) $this->migrationPath === ['@app/migrations']) {
            $paths = [];
            foreach (['@app/migrations', '@core-pkg/console/migrations'] as $alias) {
                $real = realpath((string) \Yii::getAlias($alias, false));
                if ($real !== false && !isset($paths[$real])) {
                    $paths[$real] = $alias;
                }
            }
            $this->migrationPath = $paths !== [] ? array_values($paths) : ['@app/migrations'];
        }
    }

    public function afterAction($action, $result)
    {
        $result = parent::afterAction($action, $result);
        SharedCache::dropDbCaches();

        return $result;
    }
}
