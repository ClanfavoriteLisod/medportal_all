<?php

namespace frontend\modules\patientapi\controllers;

use common\components\patient\PatientApiAccess;
use Yii;
use yii\filters\Cors;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\Response;

/**
 * Базовый контроллер API пациентов: единственное место правил доступа модуля (в контроллерах модуля behaviors() не переопределяем).
 * Только GET (и OPTIONS для предзапроса CORS; POST — только у действий из postActions()); ответ — JSON; ключ доступа — настройка patient_api.token (пусто — открыто);
 * CORS — настройка patient_api.cors_origin (пусто — выключен, «*» или адрес сайта, с которого вызывают API из браузера).
 */
abstract class SecuredController extends Controller
{
    public $enableCsrfValidation = false; // только чтение

    /** Только GET/HEAD/OPTIONS; при заданной настройке `patient_api.cors_origin` добавляется CORS-фильтр (разрешены заголовки `X-Api-Key`, `Authorization`, `Content-Type`). */
    public function behaviors()
    {
        $actions = ['*' => ['get', 'head', 'options']];
        foreach ($this->postActions() as $a) { // действия, меняющие данные (очередь): только POST
            $actions[$a] = ['post', 'options'];
        }
        $behaviors = [
            'verbs' => ['class' => VerbFilter::class, 'actions' => $actions],
        ];
        $origin = trim((string) Yii::$app->settings->get('patient_api.cors_origin'));
        if ($origin !== '') {
            $behaviors = ['corsFilter' => [
                'class' => Cors::class,
                'cors' => [
                    'Origin' => [$origin],
                    'Access-Control-Request-Method' => ['GET', 'OPTIONS'],
                    'Access-Control-Request-Headers' => ['X-Api-Key', 'Authorization', 'Content-Type'],
                    'Access-Control-Max-Age' => 3600,
                ],
            ]] + $behaviors;
        }

        return $behaviors;
    }

    /** @return string[] id действий, которые принимают только POST (по умолчанию нет: модуль только читает) */
    protected function postActions(): array
    {
        return [];
    }

    /** Ключ обязателен даже при пустой настройке patient_api.token (для адресов с данными исследований). */
    protected function tokenRequired(): bool
    {
        return false;
    }

    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        Yii::$app->response->format = Response::FORMAT_JSON;
        if (Yii::$app->request->isOptions) {
            return true; // предзапрос CORS ключ не несёт; ответит фильтр Cors
        }
        PatientApiAccess::require($this->tokenRequired());

        return true;
    }
}
