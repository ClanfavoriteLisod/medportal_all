<?php

namespace backend\controllers;

use Yii;
use Medportal\Core\Backend\DashboardController;

/**
 * Панель Backend клиники (backend/config/controller-map.php: 'dashboard' => этот класс): панель основы + блоки
 * «Подключения» (ConnectionStatus; данные подгружаются отдельным запросом actionConnections, чтобы панель открывалась сразу)
 * и «Сервер». Вид — backend/views/dashboard/index.php клиники.
 */
class ClinicDashboardController extends DashboardController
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
}
