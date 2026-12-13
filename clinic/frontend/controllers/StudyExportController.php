<?php

namespace frontend\controllers;

use common\components\action\ActionException;
use common\components\export\StudyExportService;
use common\models\StudyExport;
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\NotFoundHttpException;

/**
 * Выгрузка исследований для описания (spec/STUDY-EXPORT.md): «Выгрузить для описания» из карточки пациента (галочки у исследований),
 * раздел «Мои выгрузки». Права — AppModule::actions() модуля study_export; POST — в StaffController.
 */
class StudyExportController extends PatientBaseController
{
    /** «Мои выгрузки»: свои (с правом study_export.view_all — все), новые сверху. */
    public function actionIndex()
    {
        $q = StudyExport::find()->with(['patient.cards', 'items', 'creator'])->orderBy(['id' => SORT_DESC]);
        $all = Yii::$app->user->can('study_export.view_all');
        if (!$all) {
            $q->andWhere(['or', ['created_by' => Yii::$app->user->id], ['recipient_id' => Yii::$app->user->id]]);
        }

        return $this->render('index', ['provider' => new ActiveDataProvider(['query' => $q, 'pagination' => ['pageSize' => 50]]), 'all' => $all]);
    }

    /** Из карточки пациента (вкладка «Исследования» рентгенолога): POST iuids[], recipient, comment. */
    public function actionCreate(int $patient)
    {
        $p = $this->findPatient($patient);
        $req = Yii::$app->request;
        try {
            StudyExportService::create($p, (array) $req->post('iuids', []), (int) Yii::$app->user->id, (int) $req->post('recipient') ?: null, (string) $req->post('comment', ''));
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Выгрузка для описания создана: исследования скачиваются, письмо придёт, когда архив будет на сервере. Ход — в «Мои выгрузки».'));
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['/patient/view', 'id' => $p->id, '#' => 'pv-studies']);
    }

    public function actionRetry(int $id)
    {
        $e = $this->findExport($id);
        if ($e->status !== StudyExport::ERROR) {
            Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Повторить можно только выгрузку с ошибкой.'));
        } else {
            StudyExportService::retry($e);
        }

        return $this->redirect(['index']);
    }

    public function actionResend(int $id)
    {
        try {
            StudyExportService::resend($this->findExport($id));
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Письмо отправлено ещё раз.'));
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['index']);
    }

    /** Удалить архив с сервера сейчас. */
    public function actionDelete(int $id)
    {
        $e = $this->findExport($id);
        if ($e->busy()) {
            Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Выгрузка ещё готовится.'));
        } else {
            try {
                StudyExportService::remove($e);
            } catch (\Throwable $ex) {
                Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Не удалось удалить архив с сервера: {error}', ['error' => $ex->getMessage()]));
            }
        }

        return $this->redirect(['index']);
    }

    private function findExport(int $id): StudyExport
    {
        $e = StudyExport::findOne($id);
        $uid = (int) Yii::$app->user->id;
        if ($e === null || (!Yii::$app->user->can('study_export.view_all') && (int) $e->created_by !== $uid && (int) $e->recipient_id !== $uid)) {
            throw new NotFoundHttpException(Yii::t('medadmin', 'Выгрузка не найдена.'));
        }

        return $e;
    }
}
