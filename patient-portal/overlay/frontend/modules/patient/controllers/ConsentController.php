<?php

namespace frontend\modules\patient\controllers;

use common\components\portal\Consent;
use common\components\portal\PatientAuth;
use Yii;

/** Согласия пациента после входа: cookies и использование портала с передачей данных в хранилище ЕС/США. Пока их нет, кабинет закрыт (PatientAccess). */
class ConsentController extends SecuredController
{
    public function actionIndex()
    {
        return $this->render('index', [
            'cookies' => \common\components\i18n\PortalText::setting('consent.cookies_text'),
            'terms' => \common\components\i18n\PortalText::setting('consent.terms_text'),
        ]);
    }

    public function actionAccept()
    {
        $request = Yii::$app->request;
        if ($request->post('cookies') !== '1' || $request->post('terms') !== '1') {
            Yii::$app->session->setFlash('danger', Yii::t('portal', 'Чтобы пользоваться порталом, нужно принять оба согласия.'));

            return $this->redirect(['/patient/consent/index']);
        }
        Consent::accept((int) PatientAuth::current()->id, (string) $request->getUserIP(), (string) $request->getUserAgent());

        return $this->redirect(['/patient/default/index']);
    }
}
