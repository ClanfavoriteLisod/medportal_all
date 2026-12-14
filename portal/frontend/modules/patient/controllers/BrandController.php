<?php

namespace frontend\modules\patient\controllers;

use common\components\portal\Branding;
use Yii;
use yii\web\Controller;
use yii\web\NotFoundHttpException;

/** Логотип клиники: публичная картинка (нужна и на странице входа), без данных пациентов. Поэтому без фильтра доступа кабинета. */
class BrandController extends Controller
{
    public function actionLogo()
    {
        $logo = Branding::logo();
        if ($logo === null) {
            throw new NotFoundHttpException(Yii::t('portal', 'Не найдено.'));
        }
        $h = Yii::$app->response->headers;
        $h->set('Cache-Control', 'public, max-age=86400');
        $h->set('X-Content-Type-Options', 'nosniff');

        return Yii::$app->response->sendFile($logo['path'], 'logo', ['inline' => true, 'mimeType' => $logo['mime']]);
    }
}
