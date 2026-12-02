<?php

namespace console\controllers;

use common\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Инициализация RBAC (роли/права) и назначение ролей пользователям.
 *
 * Перед первым запуском накати таблицы RBAC (стандартные, из самого Yii2):
 *   php yii migrate --migrationPath=@yii/rbac/migrations
 *
 * Компонент authManager (yii\rbac\DbManager) уже настроен в
 * common/config/main.php. Дальше:
 *   php yii rbac/init
 *   php yii user/create ivan pass123
 *   php yii rbac/assign admin 1     -- полный доступ к Backend и Frontend
 *
 * Роли, права и пользователей дальше можно вести из Backend
 * (раздел «Администрирование»).
 *
 * Встроенные элементы ядра (имена зашиты в коде, backend\models\AuthItemForm::PROTECTED):
 *   права: manageSystem (весь Backend), accessFrontend (Frontend)
 *   роли:  admin (оба права), user (accessFrontend)
 * Свои роли и права проект добавляет в actionInit() через те же
 * $ensurePermission / $ensureRole / $ensureChild.
 */
class RbacController extends Controller
{
    /**
     * Создаёт встроенные роли/права, ЕСЛИ их ещё нет. Безопасно запускать
     * повторно: существующие элементы, назначения и ваши собственные
     * роли/права не трогает (removeAll() здесь не вызываем — он стёр бы
     * всё, что настроено через Backend).
     */
    public function actionInit(): int
    {
        $auth = Yii::$app->authManager;
        if ($auth === null) {
            $this->stderr(
                "Yii::\$app->authManager не настроен. Добавь в common/config/main.php:\n" .
                "  'authManager' => ['class' => yii\\rbac\\DbManager::class],\n" .
                "и сначала накати миграции: php yii migrate --migrationPath=@yii/rbac/migrations\n"
            );

            return ExitCode::CONFIG;
        }

        $ensurePermission = static function (string $name, string $description) use ($auth) {
            $permission = $auth->getPermission($name);
            if ($permission === null) {
                $permission = $auth->createPermission($name);
                $permission->description = $description;
                $auth->add($permission);
            }

            return $permission;
        };
        $ensureRole = static function (string $name, string $description) use ($auth) {
            $role = $auth->getRole($name);
            if ($role === null) {
                $role = $auth->createRole($name);
                $role->description = $description;
                $auth->add($role);
            }

            return $role;
        };
        $ensureChild = static function ($parent, $child) use ($auth): void {
            if (!$auth->hasChild($parent, $child)) {
                $auth->addChild($parent, $child);
            }
        };

        $manageSystem = $ensurePermission('manageSystem', 'Полный доступ к Backend (пользователи, роли, права, журнал аудита)');
        $accessFrontend = $ensurePermission('accessFrontend', 'Доступ к Frontend');

        $admin = $ensureRole('admin', 'Администратор — полный доступ ко всей системе');
        $ensureChild($admin, $manageSystem);
        $ensureChild($admin, $accessFrontend); // админ тоже видит Frontend

        $user = $ensureRole('user', 'Пользователь — доступ к Frontend');
        $ensureChild($user, $accessFrontend);

        $this->stdout("Готово: роли admin (manageSystem + accessFrontend) и user (accessFrontend) на месте.\n");

        return ExitCode::OK;
    }

    public function actionAssign(string $role, int $userId): int
    {
        $auth = Yii::$app->authManager;
        $user = User::findOne($userId);
        if ($user === null) {
            $this->stderr("Пользователь id={$userId} не найден.\n");

            return ExitCode::DATAERR;
        }

        $roleObj = $auth->getRole($role);
        if ($roleObj === null) {
            $this->stderr("Роль \"{$role}\" не найдена — сначала выполни: php yii rbac/init\n");

            return ExitCode::DATAERR;
        }

        $auth->revokeAll($userId);
        $auth->assign($roleObj, $userId);

        $this->stdout("Пользователю {$user->username} (id={$userId}) назначена роль \"{$role}\".\n");

        return ExitCode::OK;
    }
}
