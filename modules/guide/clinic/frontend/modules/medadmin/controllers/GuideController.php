<?php

namespace frontend\modules\medadmin\controllers;

use common\components\cabinet\BookletMail;
use common\components\cabinet\CabinetActionException;
use common\components\guide\GuideMail;
use common\components\guide\GuideSheets;
use common\components\i18n\PortalLang;
use Yii;
use yii\web\Response;

/**
 * Инструкция для пациента из карточки: страница для печати (в окне буклета) и письмо пациенту или себе.
 * Права — GuideModule::actions() (guide.send); POST — в SecuredController.
 */
class GuideController extends PatientBaseController
{
    /** Страница печати на языке пациента (или выбранном); переключение языка — на самой странице. */
    public function actionPrint(int $id, string $lang = '')
    {
        $patient = $this->findPatient($id);
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_HTML;

        return GuideSheets::page(PortalLang::normalize($lang) ?? PortalLang::of($patient->language));
    }

    /** На почту (AJAX из окна буклета): JSON `{ok, message}`. */
    public function actionEmail(int $id)
    {
        $patient = $this->findPatient($id);
        Yii::$app->response->format = Response::FORMAT_JSON;
        try {
            return ['ok' => true, 'message' => GuideMail::send($patient, (string) Yii::$app->request->getBodyParam('to') === 'me', BookletMail::options(Yii::$app->request))];
        } catch (CabinetActionException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
