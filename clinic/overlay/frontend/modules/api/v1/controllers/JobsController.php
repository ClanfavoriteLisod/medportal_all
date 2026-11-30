<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\i18n\Tr;
use common\components\patient\EventText;
use common\models\PacsDownloadJob;
use common\models\Patient;
use common\models\StudyArchive;
use Yii;
use yii\web\NotFoundHttpException;

/**
 * Задания скачивания из PACS и их архивы (только IT, право manageSystem) — то же, что вкладка «Завантаження з PACS» карточки пациента:
 *   GET /jobs?status=&page= — общая очередь заданий с именем пациента (страница «Скачивания»);
 *   GET /patients/{id}/jobs — задания пациента с ходом, архивом и журналами (новые первыми, до 100);
 *   POST /jobs/{id}/retry — повторить задание с ошибкой или отменённое;   POST /jobs/{id}/cancel — отменить задание, которое ещё не скачивается;
 *   POST /archives/{id}/retry — повторить упаковку архива с ошибкой;   POST /archives/{id}/upload-retry — повторить выгрузку архива в хранилище.
 */
class JobsController extends SecuredController
{
    public function actionIndex(int $id)
    {
        $patient = $this->findPatient($id);
        $jobs = PacsDownloadJob::find()->where(['patient_id' => $patient->id])->orderBy(['id' => SORT_DESC])->limit(100)->all();

        return $this->ok($this->rows($jobs, false));
    }

    /** Общая очередь заданий (страница «Скачивания»): GET /jobs?status=&page=&per_page=, новые первыми; meta: total, page, per_page, statuses {код: подпись}. */
    public function actionList()
    {
        [$page, $per] = $this->paging();
        $status = (string) Yii::$app->request->get('status', '');
        $q = PacsDownloadJob::find();
        if (isset(PacsDownloadJob::statusLabels()[$status])) {
            $q->andWhere(['status' => $status]);
        }
        $total = (int) (clone $q)->count();
        $jobs = $q->orderBy(['id' => SORT_DESC])->offset(($page - 1) * $per)->limit($per)->all();

        return $this->ok($this->rows($jobs, true), ['total' => $total, 'page' => $page, 'per_page' => $per, 'statuses' => PacsDownloadJob::statusLabels()]);
    }

    /**
     * @param PacsDownloadJob[] $jobs
     * @return list<array<string,mixed>>
     */
    private function rows(array $jobs, bool $withPatient): array
    {
        $archives = StudyArchive::forJobs(array_map(static fn (PacsDownloadJob $j): int => (int) $j->id, $jobs));
        $iuids = [];
        foreach ($jobs as $j) {
            $iuids[(int) $j->patient_id][] = (string) $j->study_iuid;
        }
        $labels = [];
        foreach ($iuids as $pid => $list) {
            $labels[$pid] = $pid > 0 ? EventText::labels($pid, $list) : [];
        }
        $names = $withPatient ? Patient::namesOf(array_values(array_filter(array_keys($iuids)))) : [];

        return array_map(function (PacsDownloadJob $j) use ($archives, $labels, $names, $withPatient): array {
            $a = $archives[(int) $j->id] ?? null;
            $pid = (int) $j->patient_id;

            return [
                'id' => (int) $j->id,
                'patient' => $withPatient && $pid > 0 ? ['id' => $pid, 'name' => $names[$pid] ?? null] : null,
                'study_iuid' => (string) $j->study_iuid,
                'study_label' => $labels[$pid][(string) $j->study_iuid] ?? ($a !== null && $a->name ? (string) $a->name : Yii::t('medadmin', 'Исследование')),
                'status' => (string) $j->status,
                'status_label' => PacsDownloadJob::statusLabels()[$j->status] ?? (string) $j->status,
                'attempts' => (int) $j->attempts,
                'created_at' => (int) $j->created_at,
                'files_got' => $j->files_got !== null ? (int) $j->files_got : null,
                'files_expected' => $j->files_expected !== null ? (int) $j->files_expected : null,
                'compress' => ['done' => $j->compress_done, 'total' => $j->compress_total, 'before' => $j->compress_before, 'after' => $j->compress_after],
                'prepare' => ['done' => $j->prepare_done, 'total' => $j->prepare_total],
                'warning' => $j->warningText() !== '' ? $j->warningText() : null, // принято без служебных объектов (SR/PR/KO), которые PACS не отдал
                'error' => $j->error === null ? null : Tr::out($j->error),
                'log' => $j->log,
                'compress_log' => $j->compress_log,
                'prepare_log' => $j->prepare_log,
                'can_retry' => in_array($j->status, [PacsDownloadJob::ERROR, PacsDownloadJob::CANCELLED], true),
                'can_cancel' => in_array($j->status, [PacsDownloadJob::QUEUED, PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING, PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING], true),
                'archive' => $a === null ? null : [
                    'id' => (int) $a->id,
                    'status' => (string) $a->status,
                    'status_label' => StudyArchive::statusLabels()[$a->status] ?? (string) $a->status,
                    'name' => $a->name,
                    'size' => $a->size !== null ? (int) $a->size : null,
                    'password' => $a->status === StudyArchive::READY ? $a->plainPassword() : null,
                    'error' => $a->error === null ? null : Tr::out((string) \common\components\pacs\StudyPipeline::visibleError($a->error)),
                    'upload_status' => (string) $a->upload_status,
                    'upload_label' => StudyArchive::uploadLabels()[$a->upload_status] ?? (string) $a->upload_status,
                    'upload_error' => $a->upload_error === null ? null : Tr::out((string) \common\components\pacs\StudyPipeline::visibleError($a->upload_error)),
                    'expires_at' => $a->expires_at !== null ? (int) $a->expires_at : null,
                    'log' => $a->log,
                    'can_retry' => $a->status === StudyArchive::ERROR,
                    'can_upload_retry' => $a->status === StudyArchive::READY && $a->upload_status === StudyArchive::UP_ERROR,
                ],
            ];
        }, $jobs);
    }

    public function actionRetry(int $id)
    {
        $job = $this->job($id);
        if (!in_array($job->status, [PacsDownloadJob::ERROR, PacsDownloadJob::CANCELLED], true)) {
            return $this->fail(409, 'conflict', Yii::t('medadmin', 'Повторить можно только задание с ошибкой или отменённое.'));
        }
        $job->requeue();

        return $this->ok(['message' => Yii::t('medadmin', 'Задание снова в очереди.'), 'level' => 'success']);
    }

    public function actionCancel(int $id)
    {
        $job = $this->job($id);
        if (!in_array($job->status, [PacsDownloadJob::QUEUED, PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING, PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING], true)) {
            return $this->fail(409, 'conflict', Yii::t('medadmin', 'Отменить можно только задание в очереди, ожидающее сжатия или подготовки, сжимаемое или готовящееся.'));
        }
        if ($job->status !== PacsDownloadJob::COMPRESSING && $job->status !== PacsDownloadJob::PREPARING) {
            $job->discardFiles(); // сжимаемое и готовящееся удалит воркер, увидев отмену
        }
        $job->status = PacsDownloadJob::CANCELLED;
        $job->save(false);

        return $this->ok(['message' => Yii::t('medadmin', 'Задание отменено.'), 'level' => 'success']);
    }

    public function actionArchiveRetry(int $id)
    {
        $a = $this->archive($id);
        if ($a->status !== StudyArchive::ERROR) {
            return $this->fail(409, 'conflict', Yii::t('medadmin', 'Повторить можно только архив с ошибкой.'));
        }
        $a->status = StudyArchive::QUEUED;
        $a->attempts = 0;
        $a->retry_after = null;
        $a->error = null;
        $a->save(false);

        return $this->ok(['message' => Yii::t('medadmin', 'Упаковка архива снова в очереди.'), 'level' => 'success']);
    }

    public function actionUploadRetry(int $id)
    {
        $a = $this->archive($id);
        if ($a->status !== StudyArchive::READY || $a->upload_status !== StudyArchive::UP_ERROR) {
            return $this->fail(409, 'conflict', Yii::t('medadmin', 'Повторить можно только выгрузку с ошибкой.'));
        }
        $a->upload_status = StudyArchive::UP_PENDING;
        $a->upload_attempts = 0;
        $a->upload_retry_after = null;
        $a->upload_error = null;
        $a->save(false);

        return $this->ok(['message' => Yii::t('medadmin', 'Выгрузка снова в очереди.'), 'level' => 'success']);
    }

    private function job(int $id): PacsDownloadJob
    {
        return PacsDownloadJob::findOne($id) ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Задание не найдено.'));
    }

    private function archive(int $id): StudyArchive
    {
        return StudyArchive::findOne($id) ?? throw new NotFoundHttpException(Yii::t('medadmin', 'Архив не найден.'));
    }
}
