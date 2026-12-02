<?php

declare(strict_types=1);

namespace console\controllers;

use common\modules\ModuleRegistry;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Модули системы (spec/MODULES.md):
 *
 *   php yii module/list              модули, включён/выключен, воркеры
 *   php yii module/sync-permissions  создать в RBAC права, объявленные модулями (повторно безопасно)
 *   php yii module/check-tables      таблицы БД без модуля-владельца и объявленные, но отсутствующие
 *   php yii module/enable <id>       включить модуль
 *   php yii module/disable <id>      выключить модуль
 */
class ModuleController extends Controller
{
    public function actionList(): int
    {
        foreach (ModuleRegistry::all() as $id => $m) {
            $state = ModuleRegistry::isEnabled($id) ? 'вкл ' : 'выкл';
            $workers = $m->workers() !== [] ? '  воркеры: ' . implode(', ', $m->workers()) : '';
            $this->stdout(sprintf("%s  %-10s %s%s\n", $state, $id, $m->title(), $workers));
        }

        return ExitCode::OK;
    }

    public function actionSyncPermissions(): int
    {
        $auth = Yii::$app->authManager;
        $added = 0;
        foreach (ModuleRegistry::all() as $m) {
            foreach ($m->permissions() as $name => $title) {
                $p = $auth->getPermission($name);
                if ($p === null) {
                    $p = $auth->createPermission($name);
                    $p->description = $title;
                    $auth->add($p);
                    $added++;
                } elseif ($p->description !== $title) {
                    $p->description = $title;
                    $auth->update($name, $p);
                }
            }
        }
        $this->stdout("Права модулей: добавлено {$added}.\n");

        return ExitCode::OK;
    }

    public function actionCheckTables(): int
    {
        $db = Yii::$app->db;
        $prefix = (string) $db->tablePrefix;
        $tables = [];
        foreach ($db->getSchema()->getTableNames('', true) as $t) {
            $tables[] = $prefix !== '' && str_starts_with($t, $prefix) ? substr($t, strlen($prefix)) : $t;
        }
        $owners = ModuleRegistry::tableOwners();
        $orphans = array_diff($tables, array_keys($owners), ModuleRegistry::CORE_TABLES);
        $missing = array_diff(array_keys($owners), $tables);
        sort($orphans);
        sort($missing);
        $this->stdout('Без модуля-владельца: ' . ($orphans === [] ? 'нет' : implode(', ', $orphans)) . "\n");
        $this->stdout('Объявлены модулями, но нет в этой БД (таблицы другого приложения — это нормально): ' . ($missing === [] ? 'нет' : implode(', ', $missing)) . "\n");

        return ExitCode::OK;
    }

    public function actionEnable(string $id): int
    {
        return $this->set($id, true);
    }

    public function actionDisable(string $id): int
    {
        return $this->set($id, false);
    }

    private function set(string $id, bool $enabled): int
    {
        try {
            ModuleRegistry::setEnabled($id, $enabled);
        } catch (\InvalidArgumentException $e) {
            $this->stderr($e->getMessage() . "\n");

            return ExitCode::DATAERR;
        }
        $this->stdout(($enabled ? 'Включён' : 'Выключен') . " модуль «{$id}». Воркеры подхватят на следующем проходе.\n");

        return ExitCode::OK;
    }
}
