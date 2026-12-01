<?php

namespace console\controllers;

use common\models\User;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Управление учётками входа (Backend/Frontend) через консоль — нужно для
 * создания первого администратора (дальше пользователи ведутся в Backend).
 *
 *   php yii user/create ivan "секретный-пароль"
 */
class UserController extends Controller
{
    public function actionCreate(string $username, string $password): int
    {
        if (User::findByUsername($username) !== null) {
            $this->stderr("Пользователь \"{$username}\" уже существует.\n");

            return ExitCode::DATAERR;
        }

        $user = new User();
        $user->username = $username;
        $user->setPassword($password);
        $user->generateAuthKey();

        if (!$user->save()) {
            $this->stderr(implode("\n", $user->getErrorSummary(true)) . "\n");

            return ExitCode::DATAERR;
        }

        $this->stdout("Пользователь \"{$username}\" создан, id={$user->id}.\n");
        $this->stdout("Дальше назначь роль: php yii rbac/assign admin {$user->id}  (или user)\n");

        return ExitCode::OK;
    }
}
