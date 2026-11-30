<?php

declare(strict_types=1);

namespace common\components\rbac;

use Yii;
use yii\rbac\DbManager;

/**
 * Менеджер прав с режимом «Дивитись як роль» (для администратора системы): пока в сессии frontend выбрана роль,
 * права текущего пользователя в интерфейсе вычисляются по этой роли, а не по его настоящим — можно увидеть страницу так,
 * как её видит, например, мед.администратор. Всё остальное — штатный DbManager.
 */
class ViewAsAuthManager extends DbManager
{
    public function checkAccess($userId, $permissionName, $params = [])
    {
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
