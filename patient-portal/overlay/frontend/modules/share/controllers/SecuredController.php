<?php

namespace frontend\modules\share\controllers;

use frontend\modules\share\components\ShareAccess;
use yii\filters\VerbFilter;
use yii\web\Controller;

/** Базовый контроллер мини-портала: доступ (ShareAccess) и разрешённые методы — единственное место правил модуля; страницы не кэшируются и не встраиваются во фреймы. */
abstract class SecuredController extends Controller
{
    public function behaviors()
    {
        return array_merge(parent::behaviors(), [
            'access' => ['class' => ShareAccess::class],
            'verbs' => ['class' => VerbFilter::class, 'actions' => ['exchange' => ['post'], 'password' => ['post'], 'exit' => ['post']]],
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
