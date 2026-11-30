<?php

namespace backend\controllers;

use common\models\AuditLog;
use common\models\User;
use Yii;

/**
 * Стартовая страница Backend (backend/config/main.php: 'defaultRoute' => 'dashboard').
 * В ядре — только сводка по пользователям и последние записи журнала
 * аудита; проект добавляет свои счётчики сюда и во вью dashboard/index.php. Проект clinic добавил блок «Подключения»
 * (ConnectionStatus; данные подгружаются отдельным запросом actionConnections, чтобы панель открывалась сразу).
 */
class DashboardController extends SecuredController
{
    /** Состояние подключений (JSON) для блока на панели: кэш 5 минут, ?fresh=1 — перепроверить. */
    public function actionConnections(bool $fresh = false)
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        Yii::$app->response->headers->set('Cache-Control', 'no-store');
        @set_time_limit(180);

        return \common\components\health\ConnectionStatus::get($fresh);
    }

    /** «Живые» счётчики сервера (процессор, память, нагрузка, сеть) для блока «Сервер»: панель опрашивает раз в несколько секунд и считает скорость по разнице. */
    public function actionServerLive()
    {
        Yii::$app->response->format = \yii\web\Response::FORMAT_JSON;
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return \common\components\health\SystemMetrics::live();
    }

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
