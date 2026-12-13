<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\i18n\Tr;
use common\components\action\ActionException;
use common\components\storage\StorageCheck;
use common\components\storage\StorageRegistry;
use common\components\sync\PortalPublisher;
use common\models\PacsDownloadJob;
use common\models\PacsStudySize;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientStudyApproval;
use common\models\StudyArchive;
use Yii;

/**
 * Действия мед.администратора с исследованием и его архивом: ссылка на скачивание, повторная выгрузка, создание заново,
 * удаление архива. Общий код страницы кабинета (StudyController). Исследование передаётся строкой поиска PACS
 * (StudyDecision::find). Каждое действие возвращает сообщение об успехе или бросает ActionException с причиной.
 */
final class StudyActions
{
    /**
     * Ссылка на скачивание готового архива: подписанная ссылка на объект в хранилище создаётся в момент запроса (действует
     * storage.url_ttl_hours). Если срок хранения отсчитывается от первого скачивания (storage.retention_start = download), он начинается здесь.
     */
    public static function downloadUrl(Patient $patient, string $iuid): string
    {
        $a = StudyArchive::find()
            ->where(['patient_id' => $patient->id, 'study_iuid' => $iuid, 'status' => StudyArchive::READY, 'upload_status' => StudyArchive::UP_DONE])
            ->orderBy(['id' => SORT_DESC])->one();
        if ($a === null || $a->storage_key === null) {
            throw new ActionException(Yii::t('medadmin', 'Архив исследования ещё не выгружен в хранилище.'));
        }
        if (ArchiveUploadService::isExpired($a->expires_at !== null ? (int) $a->expires_at : null, time())) {
            throw new ActionException(Yii::t('medadmin', 'Срок хранения архива в хранилище истёк.'));
        }
        if (StorageCheck::check((string) $a->storage_key, $a->storage_code, true)[0] === StorageCheck::MISSING) { // перед выдачей ссылки — без кэша
            throw new ActionException(Yii::t('medadmin', 'Файл архива не найден в его хранилище («{storage}»; его могли удалить или хранилище недоступно): {key}. Воспользуйтесь «Выгрузить заново» (если локальный файл архива ещё есть на сервере) или «Создать заново».', ['storage' => StorageRegistry::label($a->storage_code), 'key' => $a->storage_key]));
        }
        try {
            $settings = Yii::$app->settings;
            $url = StorageRegistry::forCode($a->storage_code)->presignDownload((string) $a->storage_key, max(60, 3600 * (int) $settings->get('storage.url_ttl_hours')), $a->name . '.zip');
        } catch (\Throwable $e) {
            throw new ActionException(Yii::t('medadmin', 'Не удалось получить ссылку из хранилища: {error}', ['error' => mb_strimwidth($e->getMessage(), 0, 200, '…')]), 502);
        }
        if ($a->expires_at === null && (string) $settings->get('storage.retention_start') === 'download') {
            $a->expires_at = ArchiveUploadService::expiresAt(time(), ArchiveUploadService::retentionDaysFor($a), 'upload'); // отсчёт с первого скачивания
            $a->save(false);
        }
        PatientEvent::study((int) $a->patient_id, (string) $a->study_iuid, 'download_link', Tr::src('выдана ссылка на скачивание архива'));

        return $url;
    }

    /**
     * Выгрузить архив в хранилище заново (хранилище сменили или объект пропал): нужен локальный файл архива на сервере клиники.
     * Ссылка будет новой; пациент пока видит «Готується».
     */
    public static function reupload(Patient $patient, array $st): string
    {
        $iuid = (string) $st['study_iuid'];
        $a = StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid, 'status' => StudyArchive::READY])->orderBy(['id' => SORT_DESC])->one();
        if ($a === null || $a->path === null || !is_file((string) $a->path)) {
            throw new ActionException(Yii::t('medadmin', 'Локального файла архива на сервере клиники нет — выгружать нечего. Воспользуйтесь «Создать заново» (загрузить из PACS и упаковать).'));
        }
        $old = $a->storage_key;
        $oldCode = $a->storage_code;
        $a->storage_key = null;
        $a->storage_code = null;
        $a->uploaded_at = null;
        $a->expires_at = null;
        $a->upload_status = StudyArchive::UP_PENDING;
        $a->upload_attempts = 0;
        $a->upload_retry_after = null;
        $a->upload_error = null;
        $a->save(false);
        StorageCheck::dropQuietly($old, $oldCode);
        PatientEvent::study((int) $patient->id, $iuid, 'archive_reupload', Tr::src('повторная выгрузка архива в хранилище'));
        try {
            PortalPublisher::approved($patient, $st); // пациенту «Готується», пока не будет новой ссылки
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }

        return Yii::t('medadmin', 'Выгрузка поставлена в очередь (воркер archive-upload): будет новая ссылка и срок хранения.');
    }

    /** Повторить задачу архива с ошибкой: с шага, на котором остановилась (скачанное и упакованное не повторяется). */
    public static function retry(Patient $patient, array $st): string
    {
        $iuid = (string) $st['study_iuid'];
        $a = StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid])->andWhere(['not', ['task_id' => null]])->orderBy(['id' => SORT_DESC])->one();
        $task = $a?->task();
        if ($task === null || $task->status !== \Medportal\Tasks\Models\Task::ERROR) {
            throw new ActionException(Yii::t('medadmin', 'Повторить можно только подготовку архива, остановленную ошибкой.'));
        }
        \Medportal\Tasks\Engine::retry($task);
        PatientEvent::study((int) $patient->id, $iuid, 'archive_retry', Tr::src('подготовка архива продолжена после ошибки'));

        return Yii::t('medadmin', 'Подготовка архива продолжится с шага, на котором была ошибка.');
    }

    /** Создать архив заново: старый удаляется, исследование снова скачивается из PACS, упаковывается (новый пароль) и выгружается. */
    public static function rebuild(Patient $patient, array $st, int $userId): string
    {
        $iuid = (string) $st['study_iuid'];
        $ap = PatientStudyApproval::findOne(['patient_id' => $patient->id, 'study_iuid' => $iuid]);
        if ($ap === null || $ap->decision !== PatientStudyApproval::APPROVED) {
            throw new ActionException(Yii::t('medadmin', 'Сначала подтвердите исследование для пациента.'));
        }
        StudyPublication::removeArchives($patient, $iuid, Tr::src('удалено для пересоздания'));
        PatientEvent::study((int) $patient->id, $iuid, 'archive_rebuild', Tr::src('архив создаётся заново (загрузка из PACS)'));
        if (StudyTasks::enabled()) {
            PacsDownloadJob::updateAll(['status' => PacsDownloadJob::CANCELLED, 'error' => Tr::store(Tr::src('архив создаётся заново'))], ['study_iuid' => $iuid, 'profile' => PrepareProfile::PORTAL, 'status' => [PacsDownloadJob::QUEUED, PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSED, PacsDownloadJob::DONE]]);
            StudyTasks::create($patient, $st, $userId); // новая задача: скачать, обработать, упаковать (новый пароль), выгрузить
        } else {
            $job = PacsDownloadJob::latestFor([$iuid])[$iuid] ?? null;
            if ($job !== null) {
                $job->requeue();
            } else {
                PacsDownloadJob::enqueue($iuid, (int) $patient->id, $userId, isset($st['server_id']) ? (int) $st['server_id'] : null, $st);
            }
        }
        try {
            PortalPublisher::approved($patient, $st);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }

        return Yii::t('medadmin', 'Старый архив удалён, исследование поставлено на повторную загрузку из PACS. Дальше всё автоматически: упаковка, выгрузка, новая ссылка и пароль для пациента.');
    }

    /** Удалить архив исследования (хранилище, сервер клиники, база): пациент увидит, что файл недоступен; исследование остаётся подтверждённым. */
    public static function deleteArchive(Patient $patient, array $st): string
    {
        $iuid = (string) $st['study_iuid'];
        if (StudyPublication::removeArchives($patient, $iuid, Tr::src('удалено администратором')) === 0) {
            throw new ActionException(Yii::t('medadmin', 'У исследования нет архива.'));
        }
        // скачанное исследование больше не существует на сервере: задание не должно оставаться «скачано» (повторное подтверждение создаст новое)
        PacsDownloadJob::updateAll(['status' => PacsDownloadJob::CANCELLED, 'error' => Tr::store(Tr::src('архив удалён администратором'))], ['study_iuid' => $iuid, 'profile' => 'portal', 'status' => PacsDownloadJob::DONE]);
        try {
            PortalPublisher::archiveRemoved($patient, $st);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }

        return Yii::t('medadmin', 'Архив удалён. Пациент видит, что файл недоступен; создать новый можно кнопкой «Создать заново».');
    }
}
