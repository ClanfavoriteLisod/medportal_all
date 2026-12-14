<?php

namespace frontend\modules\patient\controllers;

use frontend\modules\patient\components\PatientAccess;
use yii\filters\VerbFilter;
use yii\web\Controller;

/**
 * Базовый контроллер кабинета пациента: доступ (PatientAccess) и разрешённые методы — единственное место правил модуля, в дочерних
 * контроллерах behaviors() не переопределяем (так же, как в backend и frontend). Страницы с данными пациента не кэшируются и не встраиваются в чужие страницы.
 */
abstract class SecuredController extends Controller
{
    public function behaviors()
    {
        return array_merge(parent::behaviors(), [
            'access' => ['class' => PatientAccess::class],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => [
                    'logout' => ['post'],
                    'init' => ['post'],
                    'complete' => ['post'],
                    'cancel' => ['post'],
                    'remove' => ['post'],
                    'set-password' => ['post'],
                    'reveal-password' => ['post'],
                    'parts' => ['post'],
                    'rebuild' => ['post'],
                    'accept' => ['post'],
                    'link-login' => ['post'],
                    'open-access' => ['post'],
                    'close-access' => ['post'],
                    'notify' => ['post'],
                    'contacts' => ['post'],
                    'email-set' => ['post'],
                    'played' => ['post'],
                ],
            ],
        ]);
    }

    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        $h = \Yii::$app->response->headers;
        $h->set('Cache-Control', 'no-store, no-cache, must-revalidate');
        $h->set('X-Frame-Options', 'DENY');
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('Referrer-Policy', 'same-origin');

        return true;
    }
}
