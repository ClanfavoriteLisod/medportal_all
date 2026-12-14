<?php

namespace console\controllers;

use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Роли и права проекта «clinic» поверх встроенных ядра (после `php yii rbac/init`):
 *
 *   php yii clinic-rbac/init
 *
 *   право accessMedadmin — мед.администратор (вход в кабинет сотрудника — staff.cabinet, права модулей — ClinicGrants)
 *   право accessDoctor   — модуль врачей (на будущее, модуль пока не написан)
 *   роль  medadmin       — accessFrontend + accessMedadmin
 *   роль  doctor         — accessFrontend + accessDoctor
 *
 * Роли оформляются группами доступа (backend → Система → Группы доступа), если групп для них ещё нет.
 * Безопасно запускать повторно: существующее не трогает. Роль, переименованную под группу AD (medadmin → G_PatAdministrator),
 * заново не создаёт: роль считается на месте, если право accessMedadmin / accessDoctor уже даёт какая-то роль, кроме admin.
 */
class ClinicRbacController extends Controller
{
    public function actionInit(): int
    {
        $auth = Yii::$app->authManager;
        if ($auth->getPermission('accessFrontend') === null) {
            $this->stderr("Сначала выполните: php yii rbac/init\n");

            return ExitCode::CONFIG;
        }

        $permission = static function (string $name, string $description) use ($auth) {
            $item = $auth->getPermission($name);
            if ($item === null) {
                $item = $auth->createPermission($name);
                $item->description = $description;
                $auth->add($item);
            }

            return $item;
        };
        $role = static function (string $name, string $description) use ($auth) {
            $item = $auth->getRole($name);
            if ($item === null) {
                $item = $auth->createRole($name);
                $item->description = $description;
                $auth->add($item);
            }

            return $item;
        };
        $child = static function ($parent, $item) use ($auth): void {
            if (!$auth->hasChild($parent, $item)) {
                $auth->addChild($parent, $item);
            }
        };

        $frontend = $auth->getPermission('accessFrontend');
        $accessMedadmin = $permission('accessMedadmin', 'Модуль мед.администратора');
        $accessDoctor = $permission('accessDoctor', 'Модуль врачей');

        // есть ли роль (кроме admin), которая уже даёт право — тогда роль переименована, а не потеряна
        $granted = static function (string $permissionName) use ($auth): bool {
            foreach ($auth->getRoles() as $r) {
                if ($r->name !== 'admin' && isset($auth->getPermissionsByRole($r->name)[$permissionName])) {
                    return true;
                }
            }

            return false;
        };

        $newRoles = []; // роли, созданные этим запуском (новая установка) — им права модулей по умолчанию
        if ($auth->getRole('medadmin') !== null || !$granted('accessMedadmin')) {
            if ($auth->getRole('medadmin') === null) {
                $newRoles = ['medadmin', 'admin']; // первый запуск: admin тоже ещё без прав модулей
            }
            $medadmin = $role('medadmin', 'Мед.администратор');
            $child($medadmin, $frontend);
            $child($medadmin, $accessMedadmin);
        }

        if ($auth->getRole('doctor') !== null || !$granted('accessDoctor')) {
            if ($auth->getRole('doctor') === null) {
                $newRoles[] = 'doctor';
            }
            $doctor = $role('doctor', 'Врач');
            $child($doctor, $frontend);
            $child($doctor, $accessDoctor);
        }

        // admin видит всё, в том числе модуль мед.администратора
        $admin = $auth->getRole('admin');
        if ($admin !== null) {
            $child($admin, $accessMedadmin);
        }

        // права по действиям (patient.view, study.decide…): существующим ролям их выдала миграция m261203_100001, новым — здесь;
        // уже настроенные роли не трогаем — права меняют галочками в backend → Группы доступа
        \common\components\rbac\ClinicGrants::ensurePermissions();
        if ($newRoles !== []) {
            $given = \common\components\rbac\ClinicGrants::apply($newRoles);
            $this->stdout('Права модулей по умолчанию: ' . implode(', ', array_map(static fn (string $r, int $n): string => "{$r} +{$n}", array_keys($given), $given)) . "\n");
        }

        // роли — группы доступа 1:1 (spec/MODULES.md, раздел 3); таблицы нет (миграции не выполнены) — пропускаем
        if (Yii::$app->db->getTableSchema('{{%access_group}}', true) !== null) {
            $adopted = \common\components\rbac\AccessGroups::adoptRoles(['medadmin', 'doctor', 'admin']);
            if ($adopted !== []) {
                $this->stdout('Группы доступа созданы для ролей: ' . implode(', ', $adopted) . "\n");
            }
        }

        $this->stdout("Готово: права accessMedadmin и accessDoctor и роли с ними на месте.\n");

        return ExitCode::OK;
    }
}
