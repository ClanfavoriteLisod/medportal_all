<?php

namespace frontend\controllers;

use common\components\action\ActionException;
use common\components\export\StudyExportService;
use common\models\StudyExport;
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\NotFoundHttpException;
use yii\web\UploadedFile;

/**
 * Выгрузка исследований для описания (spec/STUDY-EXPORT.md): «Выгрузить для описания» из карточки пациента (галочки у исследований),
 * раздел «Мои выгрузки». Права — AppModule::actions() модуля study_export; POST — в StaffController.
 */
class StudyExportController extends PatientBaseController
{
    public function actions(): array
    {
        return ['live-ticket' => \frontend\components\LiveTicketAction::class]; // живые обновления страницы (docs/LIVE.md)
    }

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

    /** Из карточки пациента (вкладка «Выгрузка для описания»): POST iuids[], recipient, comment. */
    public function actionCreate(int $patient)
    {
        $p = $this->findPatient($patient);
        $req = Yii::$app->request;
        $docs = Yii::$app->user->can('study_export.documents'); // блок «Документы для врача» — по своему праву
        $files = $docs ? array_map(static fn (UploadedFile $f) => [$f->tempName, $f->name], UploadedFile::getInstancesByName('doc_files')) : [];
        try {
            StudyExportService::create($p, (array) $req->post('iuids', []), (int) Yii::$app->user->id, (int) $req->post('recipient') ?: null, (string) $req->post('comment', ''),
                $docs ? (array) $req->post('doc_ids', []) : [], $files,
                $docs && Yii::$app->user->can('mis_document.view') ? (array) $req->post('mis_docs', []) : []);
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Выгрузка для описания создана: исследования скачиваются, письмо придёт, когда архив будет на сервере. Ход — в «Мои выгрузки».'));
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->redirect(['/patient/view', 'id' => $p->id, '#' => 'pv-export']);
    }

    public function actionRetry(int $id)
    {
        $e = $this->findExport($id);
        if ($e->status !== StudyExport::ERROR) {
            Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Повторить можно только выгрузку с ошибкой.'));
        } else {
            StudyExportService::retry($e);
        }

        return $this->back($e ?? null);
    }

    public function actionResend(int $id)
    {
        $x = $this->findExport($id);
        try {
            StudyExportService::resend($x);
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Письмо отправлено ещё раз.'));
        } catch (ActionException $e) {
            Yii::$app->session->setFlash('danger', $e->getMessage());
        }

        return $this->back($x);
    }

    /** Удалить архив с сервера сейчас; выгрузку, которая ещё готовится или с ошибкой, — отменить. */
    public function actionDelete(int $id)
    {
        $e = $this->findExport($id);
        if ($e->busy() || $e->status === StudyExport::ERROR) { // ещё готовится или с ошибкой — «Отменить»
            try {
                StudyExportService::cancel($e);
                Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Выгрузка отменена.'));
            } catch (ActionException $ex) {
                Yii::$app->session->setFlash('danger', $ex->getMessage());
            }
        } elseif (Yii::$app->request->get('cancel')) {
            // нажали «Отменить» на странице, которая не успела обновиться, а выгрузка уже ушла: архив не удаляем — это другая кнопка
            Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Выгрузка уже отправлена — отменять нечего. Удалить архив с сервера можно кнопкой «Удалить с сервера».'));
        } else {
            try {
                StudyExportService::remove($e);
            } catch (\Throwable $ex) {
                Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Не удалось удалить архив с сервера: {error}', ['error' => $ex->getMessage()]));
            }
        }

        return $this->back($e ?? null);
    }

    /** Назад туда, откуда нажали: карточка пациента (back=patient, вкладка «Выгрузка для описания») или «Мои выгрузки». */
    private function back(?StudyExport $e)
    {
        if ($e !== null && Yii::$app->request->get('back') === 'patient') {
            return $this->redirect(['/patient/view', 'id' => $e->patient_id, '#' => 'pv-export']);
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
