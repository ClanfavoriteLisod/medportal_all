<?php

declare(strict_types=1);

namespace common\components\security;

use common\models\LoginForm;
use common\models\User;
use Yii;

/**
 * Повторный ввод пароля перед опасным действием (скачать копию, восстановить, установить версию; spec/BACKUP-UPDATE.md, 4):
 * локальная учётная запись — пароль из базы, доменная — проверка в каталоге (LDAP bind), без повторного входа.
 * Неудачные попытки считает та же защита от перебора, что и вход (LoginThrottle).
 */
final class PasswordConfirm
{
    public static function check(?User $user, string $password): bool
    {
        if ($user === null || $password === '') {
            return false;
        }
        if ($user->auth_source === User::AUTH_LOCAL) {
            return $user->status === User::STATUS_ACTIVE && $user->validatePassword($password);
        }
        if (!LoginForm::isLdapEnabled()) {
            return false;
        }
        try {
            return Yii::$app->get('ldap')->authenticate((string) $user->username, $password) !== null;
        } catch (\Throwable $e) {
            Yii::error('LDAP при подтверждении пароля: ' . $e->getMessage(), 'ldap');

            return false;
        }
    }
}
