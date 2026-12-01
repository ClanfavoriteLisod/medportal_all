<?php

declare(strict_types=1);

namespace common\components\rbac;

use common\modules\ModuleRegistry;
use Yii;
use yii\rbac\DbManager;

/**
 * Менеджер прав с режимом «Дивитись як роль» (для администратора системы): пока в сессии frontend выбрана роль,
 * права текущего пользователя в интерфейсе вычисляются по этой роли, а не по его настоящим — можно увидеть страницу так,
 * как её видит, например, мед.администратор. Всё остальное — штатный DbManager.
 *
 * Права выключенного модуля (`<модуль>.*`, spec/MODULES.md) — false для всех, в том числе для администратора.
 */
class ViewAsAuthManager extends DbManager
{
    public function checkAccess($userId, $permissionName, $params = [])
    {
        if (!ModuleRegistry::permissionAllowed((string) $permissionName)) {
            return false;
        }
        $role = ViewAs::activeRole($this);
        if ($role !== null && (string) $userId === (string) Yii::$app->user->getId()) {
            return ViewAs::roleHas($this, $role, (string) $permissionName);
        }

        return parent::checkAccess($userId, $permissionName, $params);
    }

    /** Настоящая проверка прав пользователя — без подмены роли (нужна, чтобы понять, можно ли вообще переключать режим). */
    public function realCheckAccess($userId, string $permissionName): bool
    {
        return parent::checkAccess($userId, $permissionName, []);
    }
}
