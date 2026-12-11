<?php

namespace frontend\modules\medadmin\controllers;

use common\components\cabinet\CabinetMailTo;
use common\components\handout\Handout;
use common\components\handout\HandoutDoc;
use common\components\handout\HandoutException;
use common\components\handout\HandoutMail;
use common\components\handout\HandoutPage;
use common\components\i18n\PortalLang;
use Yii;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Окно «Печать и отправка» в карточке пациента: страница печати документа (во фрейме окна) и отправка на почту пациенту или себе.
 * Тип документа — ключ плагина точки handout.doc; право — у самого документа (HandoutDoc::permission); POST отправки — в SecuredController.
 */
class HandoutController extends PatientBaseController
{
    /** Страница печати на языке пациента (или выбранном); языки, приложения и «Печать» — на самой странице. */
    public function actionView(string $type, int $id, string $lang = '')
    {
        $patient = $this->findPatient($id);
        $doc = $this->doc($type);
        Yii::$app->response->format = Response::FORMAT_HTML;
        Yii::$app->response->headers->set('Cache-Control', 'no-store'); // в буклете входа — пароль и ключ ссылки
        try {
            $ctx = $doc->context($patient, $this->params());
        } catch (HandoutException $e) {
            return '<p style="font:15px Arial,sans-serif;color:#842029;padding:24px">' . \yii\helpers\Html::encode($e->getMessage()) . '</p>';
        }
        $doc->logged($patient, $ctx, 'print');

        return HandoutPage::page($type, $doc, $patient, $ctx, PortalLang::normalize($lang) ?? PortalLang::of($patient->language));
    }

    /** На почту (AJAX из окна): JSON `{ok, message}`. */
    public function actionSend(string $type, int $id)
    {
        $patient = $this->findPatient($id);
        $doc = $this->doc($type);
        Yii::$app->response->format = Response::FORMAT_JSON;
        try {
            $ctx = $doc->context($patient, $this->params());

            return ['ok' => true, 'message' => HandoutMail::send($type, $doc, $patient, $ctx, (string) Yii::$app->request->getBodyParam('to') === 'me', CabinetMailTo::options(Yii::$app->request))];
        } catch (HandoutException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    private function doc(string $type): HandoutDoc
    {
        $doc = Handout::doc($type);
        if ($doc === null) {
            throw new NotFoundHttpException(Yii::t('medadmin', 'Документ не найден или его модуль выключен.'));
        }
        if (!Handout::can($doc)) {
            throw new ForbiddenHttpException(Yii::t('medadmin', 'Недостаточно прав.'));
        }

        return $doc;
    }

    /** @return array<string,string> параметры документа из `p[…]` адреса */
    private function params(): array
    {
        $p = Yii::$app->request->get('p', []);

        return is_array($p) ? array_map('strval', array_filter($p, 'is_scalar')) : [];
    }
}
