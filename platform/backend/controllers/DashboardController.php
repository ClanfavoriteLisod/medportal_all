<?php

namespace backend\controllers;

use common\models\AuditLog;
use common\models\User;
use Yii;

/**
 * Стартовая страница Backend (backend/config/main.php: 'defaultRoute' => 'dashboard').
 * В ядре — только сводка по пользователям и последние записи журнала
 * аудита; проект добавляет свои счётчики сюда и во вью dashboard/index.php.
 */
class DashboardController extends SecuredController
{
    public function actionIndex()
    {
        $auth = Yii::$app->authManager;

        $stats = [
            'usersTotal' => (int) User::find()->count(),
            'usersActive' => (int) User::find()->where(['status' => User::STATUS_ACTIVE])->count(),
            'usersLdap' => (int) User::find()->where(['auth_source' => User::AUTH_LDAP])->count(),
            'roles' => count($auth->getRoles()),
        ];

        $recentLogs = AuditLog::find()
            ->with('user')
            ->orderBy(['created_at' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(10)
            ->all();

        return $this->render('index', [
            'stats' => $stats,
            'recentLogs' => $recentLogs,
        ]);
    }
}
