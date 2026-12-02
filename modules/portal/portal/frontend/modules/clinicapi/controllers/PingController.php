<?php

namespace frontend\modules\clinicapi\controllers;

use Yii;
use yii\web\Controller;
use yii\web\Response;

/** Проверка связи клиника → портал: GET /clinicapi/ping. Данных не отдаёт, авторизации пока нет (этап 1). */
class PingController extends Controller
{
    public $enableCsrfValidation = false;

    public function actionIndex()
    {
        Yii::$app->response->format = Response::FORMAT_JSON;

        return ['ok' => true, 'time' => date('c')];
    }
}
