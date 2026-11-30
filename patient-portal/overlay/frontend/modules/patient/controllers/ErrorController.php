<?php

namespace frontend\modules\patient\controllers;

use Yii;
use yii\web\HttpException;

/**
 * Страница ошибки портала (errorHandler->errorAction, см. PortalErrorPage): то же оформление, что и у остальных страниц кабинета.
 * Пациенту показывается только короткое понятное сообщение; подробности — в логах приложения. Доступна и без входа (PatientAccess::$public).
 */
class ErrorController extends SecuredController
{
    public function actionIndex()
    {
        $e = Yii::$app->errorHandler->exception;
        if ($e === null) {
            return $this->redirect(['/patient/default/index']);
        }
        $code = $e instanceof HttpException ? (int) $e->statusCode : 500;
        $texts = [
            400 => Yii::t('portal', 'Некорректный запрос.'),
            403 => Yii::t('portal', 'Доступ запрещён.'),
            404 => Yii::t('portal', 'Страница не найдена.'),
            405 => Yii::t('portal', 'Действие недоступно.'),
            429 => Yii::t('portal', 'Слишком много запросов. Попробуйте чуть позже.'),
        ];

        return $this->render('index', ['code' => $code, 'text' => $texts[$code] ?? Yii::t('portal', 'Произошла ошибка. Попробуйте позже или обратитесь к своему администратору.')]);
    }
}
