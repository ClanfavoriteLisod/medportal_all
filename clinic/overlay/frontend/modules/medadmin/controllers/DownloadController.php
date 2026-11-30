<?php

namespace frontend\modules\medadmin\controllers;

use common\models\PacsDownloadJob;
use common\models\Patient;
use common\models\StudyArchive;
use Yii;
use yii\data\ActiveDataProvider;
use yii\web\NotFoundHttpException;

/**
 * Скачивания исследований из PACS (ТЗ И-5, И-15): очередь заданий, статус, причина ошибки и повтор. Доступ — общие правила модуля (SecuredController).
 */
class DownloadController extends SecuredController
{
    public function actionIndex(string $status = '')
    {
        $query = PacsDownloadJob::find()->orderBy(['id' => SORT_DESC]);
        if (isset(PacsDownloadJob::statusLabels()[$status])) {
            $query->andWhere(['status' => $status]);
        }
        $provider = new ActiveDataProvider(['query' => $query, 'pagination' => ['pageSize' => 50]]);
        $patients = [];
        foreach ($provider->getModels() as $j) {
            if ($j->patient_id) {
                $patients[(int) $j->patient_id] = true;
            }
        }
        $names = $patients === [] ? [] : Patient::namesOf(array_keys($patients));

        $archives = StudyArchive::forJobs(array_map(static fn ($j) => (int) $j->id, $provider->getModels()));

        return $this->render('index', ['provider' => $provider, 'status' => $status, 'names' => $names, 'archives' => $archives]);
    }

    /** Повторить задание вручную (ошибка или отмена). */
    public function actionRetry(int $id)
    {
        $job = $this->find($id);
        if (in_array($job->status, [PacsDownloadJob::ERROR, PacsDownloadJob::CANCELLED], true)) {
            $job->requeue();
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Задание снова в очереди.'));
        } else {
            Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Повторить можно только задание с ошибкой или отменённое.'));
        }

        return $this->back(['index']);
    }

    /** Повторить упаковку архива (скачанное остаётся, если папка исследования ещё есть). */
    public function actionArchiveRetry(int $id)
    {
        $a = StudyArchive::findOne($id) ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Архив не найден.'));
        if ($a->status === StudyArchive::ERROR) {
            $a->status = StudyArchive::QUEUED;
            $a->attempts = 0;
            $a->retry_after = null;
            $a->error = null;
            $a->save(false);
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Упаковка архива снова в очереди.'));
        } else {
            Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Повторить можно только архив с ошибкой.'));
        }

        return $this->back(['index']);
    }

    /** Повторить выгрузку архива в хранилище. */
    public function actionUploadRetry(int $id)
    {
        $a = StudyArchive::findOne($id) ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Архив не найден.'));
        if ($a->status === StudyArchive::READY && $a->upload_status === StudyArchive::UP_ERROR) {
            $a->upload_status = StudyArchive::UP_PENDING;
            $a->upload_attempts = 0;
            $a->upload_retry_after = null;
            $a->upload_error = null;
            $a->save(false);
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Выгрузка снова в очереди.'));
        } else {
            Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Повторить можно только выгрузку с ошибкой.'));
        }

        return $this->back(['index']);
    }

    /** Отменить задание, ещё не начавшееся или дошедшее до сжатия (скачивающееся отменить нельзя: приёмник занят процессом). */
    public function actionCancel(int $id)
    {
        $job = $this->find($id);
        if (in_array($job->status, [PacsDownloadJob::QUEUED, PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING, PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING], true)) {
            // в очереди, после скачивания или после сжатия никто файлы не обрабатывает — удаляем сразу; сжимаемое и готовящееся удалит воркер, увидев отмену
            if ($job->status !== PacsDownloadJob::COMPRESSING && $job->status !== PacsDownloadJob::PREPARING) {
                $job->discardFiles();
            }
            $job->status = PacsDownloadJob::CANCELLED;
            $job->save(false);
            Yii::$app->session->setFlash('success', Yii::t('medadmin', 'Задание отменено.'));
        } else {
            Yii::$app->session->setFlash('danger', Yii::t('medadmin', 'Отменить можно только задание в очереди, ожидающее сжатия или подготовки, сжимаемое или готовящееся.'));
        }

        return $this->back(['index']);
    }

    private function find(int $id): PacsDownloadJob
    {
        return PacsDownloadJob::findOne($id) ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Задание не найдено.'));
    }

    /** После действия: в карточку пациента (на нужную вкладку), если оно вызвано оттуда (GET back=<ИД пациента>), иначе на страницу списка. */
    private function back(array $default)
    {
        $patientId = (int) Yii::$app->request->get('back');

        return $patientId > 0 ? $this->redirect(['patient/view', 'id' => $patientId, 'tab' => 'downloads']) : $this->redirect($default);
    }
}
