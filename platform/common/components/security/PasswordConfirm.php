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
 * Настройка `auth.confirm_password` (модуль «Система», по умолчанию вкл.): выключено — пароль не спрашивается.
 */
final class PasswordConfirm
{
    /** Спрашивать ли пароль (настройка auth.confirm_password). */
    public static function required(): bool
    {
        return (bool) (Yii::$app->settings->get('auth.confirm_password') ?? true);
    }

    public static function check(?User $user, string $password): bool
    {
        if ($user === null) {
            return false;
        }
        if (!self::required()) {
            return true;
        }
        if ($password === '') {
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
