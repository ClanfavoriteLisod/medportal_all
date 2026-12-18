<?php

declare(strict_types=1);

namespace common\components\study;

use common\components\action\ActionException;
use common\components\archive\ArchiveRemoval;
use common\components\archive\ArchiveRetention;
use common\components\i18n\Tr;
use common\components\pacs\PacsStudyFinder;
use common\components\storage\StorageCheck;
use common\components\storage\StorageRegistry;
use common\components\sync\PortalPublisher;
use common\models\Branch;
use common\models\PacsStudySize;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PatientMisCard;
use common\models\PatientStudyApproval;
use common\models\StudyArchive;
use Yii;

/**
 * Действия мед.администратора с исследованием (spec/NAMING.md, роль «Actions»): решение (подтвердить / скрыть / снять), ссылка на скачивание,
 * «Повторить», «Создать заново», «Выгрузить заново», удаление архива. Общий код страниц кабинета (StudyController) и API.
 * Исследование передаётся строкой поиска PACS (find()). Каждое действие возвращает сообщение об успехе или бросает ActionException с причиной;
 * decide() возвращает [уровень, сообщение].
 */
final class StudyActions
{
    /** Допустимые значения решения. */
    public const DECISIONS = [\common\models\PatientStudyApproval::APPROVED, \common\models\PatientStudyApproval::HIDDEN, 'pending'];

    /** Исследование пациента из PACS по Study UID (данные поиска PacsStudyFinder). @throws \yii\web\NotFoundHttpException */
    public static function find(Patient $patient, string $iuid): array
    {
        $info = PacsStudyFinder::forPatient($patient, PatientMisCard::find()->where(['patient_id' => $patient->id])->andWhere(PatientMisCard::current())->all(), Branch::find()->indexBy('id')->all());
        foreach ($info['studies'] as $st) {
            if ($st['study_iuid'] === $iuid) {
                return $st;
            }
        }
        throw new \yii\web\NotFoundHttpException(Yii::t('medadmin', 'Исследование не найдено у этого пациента.'));
    }

    /**
     * Решение мед.администратора: approved — показать пациенту и поставить подготовку архива, hidden — скрыть, pending — снять решение.
     * Ведёт журнал пациента, очередь на портал, задачу архива (StudyTasks), срок хранения архива (StudyPublication) и согласие пациента.
     *
     * @param array $st исследование (результат find())
     * @param string $decision approved | hidden | pending
     * @param int $userId сотрудник, принявший решение
     * @return array{0:string,1:string} уровень (success | warning) и сообщение для показа сотруднику
     */
    public static function decide(Patient $patient, array $st, string $decision, int $userId): array
    {
        $iuid = (string) $st['study_iuid'];
        if ($decision === \common\models\PatientStudyApproval::APPROVED && ($stop = \common\components\cabinet\CabinetAuto::gate($patient)) !== null) {
            return ['danger', $stop]; // кабинет удалён / пациент против портала, а сотрудник не ответил: ничего не подтверждается и не выгружается
        }
        $row = \common\models\PatientStudyApproval::findOne(['patient_id' => $patient->id, 'study_iuid' => $iuid]);
        if ($decision === 'pending') {
            $row?->delete();
            \common\models\PatientEvent::study((int) $patient->id, $iuid, 'decision_reset', Tr::fmt('решение снято (было: {was})', ['was' => $row?->decision === 'approved' ? Tr::src('подтверждено') : ($row?->decision === 'hidden' ? Tr::src('скрыто') : Tr::src('не было'))]));
            try {
                \common\components\cabinet\GuestLinks::suspend($patient, $iuid); // портал удаляет исследование, ссылки ждут в клинике (spec/GUEST-LINKS.md)
            } catch (\Throwable $e) {
                Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            }
            StudyPublication::cancel($patient, $iuid);
            $result = ['success', Yii::t('medadmin', 'Решение снято: исследование снова не рассмотрено.')];
        } else {
            $row = $row ?? new \common\models\PatientStudyApproval(['patient_id' => $patient->id, 'study_iuid' => $iuid]);
            $again = !$row->isNewRecord && $row->decision === $decision; // те же решение принято повторно
            $what = $decision === 'approved' ? ($again ? Tr::src('подтверждено повторно') : Tr::src('подтверждено')) : ($again ? Tr::src('скрыто повторно') : Tr::src('скрыто'));
            $detail = !$row->isNewRecord && !$again ? Tr::fmt('{what} (было: {was})', ['what' => $what, 'was' => $row->decision === 'approved' ? Tr::src('подтверждено') : Tr::src('скрыто')]) : $what;
            \common\models\PatientEvent::study((int) $patient->id, $iuid, $decision === 'approved' ? ($again ? 'approve_again' : 'approve') : ($again ? 'hide_again' : 'hide'), $detail);
            $row->decision = $decision;
            $row->study_datetime = $st['study_datetime'] !== null ? substr((string) $st['study_datetime'], 0, 19) : null;
            $row->modality = $st['mods_in_study'] !== null ? mb_substr((string) $st['mods_in_study'], 0, 64) : null;
            $row->description = $st['study_desc'] !== null ? mb_substr((string) $st['study_desc'], 0, 255) : null;
            $row->pacs_pat_id = mb_substr((string) $st['pat_id'], 0, 64);
            $row->decided_by = $userId;
            $row->decided_at = time();
            $row->save(false);
            if ($decision === \common\models\PatientStudyApproval::APPROVED && !$again) {
                StudyPublication::restore($patient, $iuid); // до команды порталу: она несёт срок хранения архива
            }
            try {
                // сообщить порталу (ставится в очередь; если портал не настроен — ничего не происходит, проблемы портала не мешают работе администратора)
                $decision === \common\models\PatientStudyApproval::APPROVED ? \common\components\sync\PortalPublisher::approved($patient, $st) : \common\components\cabinet\GuestLinks::suspend($patient, $iuid);
            } catch (\Throwable $e) {
                Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
            }
            if ($decision === \common\models\PatientStudyApproval::APPROVED && !$again) {
                StudyPublication::notifyRepublished($patient, $iuid, $row->study_datetime);
            }
            if ($decision === \common\models\PatientStudyApproval::APPROVED) {
                // approve запускает подготовку архива в фоне (ТЗ И-5): задача «Выгрузка подтверждённого исследования» (spec/TASKS.md)
                StudyTasks::start($patient, $st, $userId);
            } else {
                    StudyPublication::cancel($patient, $iuid);
            }
            $cabinetNote = $decision === \common\models\PatientStudyApproval::APPROVED ? \common\components\cabinet\CabinetAuto::onPublish($patient, $userId) : null; // кабинет создаётся сам при публикации
            $result = ['success', $decision === 'approved' ? ($patient->cabinet === null && \common\components\cabinet\GuestLinks::enabled() ? Yii::t('medadmin', 'Исследование подтверждено: ссылка для пациента без кабинета уже в блоке исследования — буклет можно печатать сразу; архив готовится.') : Yii::t('medadmin', 'Исследование подтверждено: пациент увидит его в кабинете, загрузка поставлена в очередь.')) : Yii::t('medadmin', 'Исследование скрыто от пациента.')];
            if ($cabinetNote !== null) {
                $result[1] .= ' ' . $cabinetNote;
            }
            if ($decision === \common\models\PatientStudyApproval::APPROVED && \common\models\StudyHold::of((int) $patient->id, $iuid)?->isWaiting()) {
                $result[1] .= ' ' . Yii::t('medadmin', 'Архив будет подготовлен после разрешения врача (страница «Ожидают разрешения»).');
            }
        }

        return $result;
    }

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
        if (ArchiveRetention::isExpired($a->expires_at !== null ? (int) $a->expires_at : null, time())) {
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
            $a->expires_at = ArchiveRetention::expiresAt(time(), ArchiveRetention::daysFor($a), 'upload'); // отсчёт с первого скачивания
            $a->save(false);
        }
        PatientEvent::study((int) $a->patient_id, (string) $a->study_iuid, 'download_link', Tr::src('выдана ссылка на скачивание архива'));

        return $url;
    }

    /**
     * Выгрузить архив в хранилище заново (хранилище сменили или объект пропал): нужен локальный файл архива на сервере клиники.
     * Ссылка и пароль для пациента прежние; пациент пока видит «Готується».
     */
    public static function reupload(Patient $patient, array $st): string
    {
        $iuid = (string) $st['study_iuid'];
        $a = StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid, 'status' => StudyArchive::READY])->orderBy(['id' => SORT_DESC])->one();
        if ($a === null || $a->path === null || !is_file((string) $a->path)) {
            throw new ActionException(Yii::t('medadmin', 'Локального файла архива на сервере клиники нет — выгружать нечего. Воспользуйтесь «Создать заново» (загрузить из PACS и упаковать).'));
        }
        if ($a->task()?->status === \Medportal\Tasks\Models\Task::ACTIVE) {
            throw new ActionException(Yii::t('medadmin', 'Архив ещё готовится — дождитесь окончания.'));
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
        StorageCheck::dropQuietly($old, $oldCode, \common\components\archive\ArchiveRemovalOwner::OWNER, (string) $a->id);
        StudyTasks::reupload($a); // задача «Выгрузить архив заново»: хранилище, затем портал
        PatientEvent::study((int) $patient->id, $iuid, 'archive_reupload', Tr::src('повторная выгрузка архива в хранилище'));
        try {
            PortalPublisher::approved($patient, $st); // пациенту «Готується», пока архив не выгружен заново
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }

        return Yii::t('medadmin', 'Выгрузка поставлена в очередь: ссылка и пароль для пациента прежние, срок хранения — новый.');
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

    /** Создать архив заново: старый удаляется, исследование снова скачивается из PACS, упаковывается (пароль прежний) и выгружается. */
    public static function rebuild(Patient $patient, array $st, int $userId): string
    {
        $iuid = (string) $st['study_iuid'];
        $ap = PatientStudyApproval::findOne(['patient_id' => $patient->id, 'study_iuid' => $iuid]);
        if ($ap === null || $ap->decision !== PatientStudyApproval::APPROVED) {
            throw new ActionException(Yii::t('medadmin', 'Сначала подтвердите исследование для пациента.'));
        }
        ArchiveRemoval::remove($patient, $iuid, Tr::src('удалено для пересоздания'));
        PatientEvent::study((int) $patient->id, $iuid, 'archive_rebuild', Tr::src('архив создаётся заново (загрузка из PACS)'));
        StudyTasks::create($patient, $st, $userId); // новая задача: скачать, обработать, упаковать (пароль прежний), выгрузить
        try {
            PortalPublisher::approved($patient, $st);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }

        return Yii::t('medadmin', 'Старый архив удалён, исследование поставлено на повторную загрузку из PACS. Дальше всё автоматически: упаковка и выгрузка; ссылка и пароль для пациента прежние.');
    }

    /** Удалить архив исследования (хранилище, сервер клиники, база): пациент увидит, что файл недоступен; исследование остаётся подтверждённым. */
    public static function deleteArchive(Patient $patient, array $st): string
    {
        $iuid = (string) $st['study_iuid'];
        if (ArchiveRemoval::remove($patient, $iuid, Tr::src('удалено администратором')) === 0) {
            throw new ActionException(Yii::t('medadmin', 'У исследования нет архива.'));
        }
        try {
            PortalPublisher::archiveRemoved($patient, $st);
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');
        }

        return Yii::t('medadmin', 'Архив удалён. Пациент видит, что файл недоступен; создать новый можно кнопкой «Создать заново».');
    }
}
