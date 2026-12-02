<?php

namespace console\controllers;

use common\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Первый администратор при установке на УЖЕ существующую БД (вызывает установщик).
 *
 *   php yii admin/ensure admin "новый-пароль"
 *
 * Пользователя нет — создаёт; есть — задаёт ему новый пароль (локальный вход, учётка активна), другие его роли не трогает.
 * Роль admin назначается, если её ещё нет. Печатает «id=N created|updated»; повторный запуск безопасен.
 * В отличие от user/create не считает существующего пользователя ошибкой.
 */
class AdminController extends Controller
{
    public function actionEnsure(string $username, string $password): int
    {
        $auth = Yii::$app->authManager;
        $role = $auth->getRole('admin');
        if ($role === null) {
            $this->stderr("Роль admin не найдена — сначала выполните: php yii rbac/init\n");

            return ExitCode::CONFIG;
        }

        $user = User::findByUsername($username);
        $created = $user === null;
        if ($created) {
            $user = new User();
            $user->username = $username;
            $user->generateAuthKey();
        } else {
            $user->auth_source = User::AUTH_LOCAL;
            $user->status = User::STATUS_ACTIVE;
        }
        $user->setPassword($password);
        if (!$user->save($created)) {
            $this->stderr(implode("\n", $user->getErrorSummary(true)) . "\n");

            return ExitCode::DATAERR;
        }
        if ($auth->getAssignment('admin', $user->id) === null) {
            $auth->assign($role, $user->id);
        }

        $this->stdout(sprintf("Пользователь \"%s\": id=%d %s.\n", $username, $user->id, $created ? 'created' : 'updated'));

        return ExitCode::OK;
    }
}
