<?php

namespace frontend\controllers;

use common\components\action\ActionException;
use common\components\hold\StudyHoldActions;
use common\components\hold\StudyHoldView;
use common\models\Patient;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * «Ожидают разрешения» (модуль study_hold, spec/STUDY-HOLD.md): исследования, которые подтверждены, но выгружаются пациенту только после
 * разрешения врача. «Врач разрешил» / «Не ждать» — здесь и в блоке исследования карточки (возврат туда, откуда нажали). Действия — только POST.
 */
class StudyHoldController extends StaffController
{
    public function actionIndex()
    {
        return $this->render('index', StudyHoldView::rows(time()) + ['configured' => StudyHoldView::sheetConfigured()]);
    }

    public function actionAllow(int $id)
    {
        $patient = $this->patient($id);

        return $this->done($patient, static fn () => StudyHoldActions::allow($patient, (string) Yii::$app->request->post('iuid'), \common\models\StudyHold::VIA_MANUAL, (int) Yii::$app->user->id));
    }

    public function actionSkip(int $id)
    {
        $patient = $this->patient($id);

        return $this->done($patient, static fn () => StudyHoldActions::skip($patient, (string) Yii::$app->request->post('iuid'), (int) Yii::$app->user->id));
    }

    private function patient(int $id): Patient
    {
        return Patient::findOne($id) ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Пациент не найден.'));
    }

    private function done(Patient $patient, callable $action)
    {
        try {
            Yii::$app->session->setFlash('success', $action());
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return Yii::$app->request->post('back') === 'card' ? $this->redirect(['patient/view', 'id' => $patient->id]) : $this->redirect(['index']);
    }
}
