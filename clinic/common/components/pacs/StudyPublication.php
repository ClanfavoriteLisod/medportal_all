<?php

namespace common\components\pacs;

use common\components\i18n\Tr;
use common\models\Patient;
use Yii;

/**
 * Что происходит с исследованием и его архивами, когда мед.администратор отменяет или возвращает публикацию
 * (решение «приховано» / «знято» / «підтверджено» в карточке пациента). Раньше это были приватные методы
 * `PatientController`; здесь они доступны и воркерам, и другим контроллерам.
 *
 * Все методы статические и работают только с БД, настройками и очередями уведомлений — без запроса и сессии.
 */
class StudyPublication
{
    /**
     * Публикацию исследования отменили (решение «приховано» или «знято»):
     *  1) всё незавершённое останавливается: задания скачивания/сжатия/подготовки отменяются, архивы, которые ещё упаковываются или выгружаются, убираются
     *     (воркеры сами сверяются с этим и бросают начатое);
     *  2) уже выгруженный архив — по настройке storage.unpublish_days: 0 — удалить сразу (хранилище, локальный файл, запись); N — срок хранения «сегодня + N дней»
     *     (короче — не трогаем). Это касается и закреплённых бессрочно: закрепление снимается.
     */
    public static function cancelPublication(Patient $patient, string $iuid): void
    {
        $J = \common\models\PacsDownloadJob::class;
        $A = \common\models\StudyArchive::class;
        if ((string) Yii::$app->settings->get('share.on_unpublish') === 'now') {
            \common\models\PortalShare::close((int) $patient->id, $iuid, null, Tr::src('публикация отменена'));
        }
        $J::updateAll(['status' => $J::CANCELLED, 'error' => Tr::store(Tr::src('публикация отменена'))], ['study_iuid' => $iuid, 'status' => [$J::QUEUED, $J::RUNNING, $J::DOWNLOADED, $J::COMPRESSING, $J::COMPRESSED, $J::PREPARING]]);
        StudyTasks::cancel((int) $patient->id, $iuid, Tr::src('публикация отменена')); // задача архива останавливается, недоделанный архив убирает её шаблон
        foreach (self::archives($patient, $iuid) as $a) {
            if ($a->status === $A::READY && $a->upload_status === $A::UP_DONE) {
                continue;
            }
            if ($a->status === $A::ERROR) {
                continue; // сломанный архив ничего не готовит
            }
            \common\components\storage\StorageCheck::dropQuietly($a->storage_key, $a->storage_code);
            if ($a->path !== null && is_file((string) $a->path)) {
                @unlink((string) $a->path);
            }
            \common\models\PatientEvent::study((int) $patient->id, $iuid, 'archive_cancel', Tr::src('подготовка архива отменена: публикация отменена'));
            $jobId = (int) $a->job_id;
            $a->remove(Tr::src('подготовка архива отменена: публикация отменена'));
            // скачанные файлы к этому моменту могли быть уже удалены упаковкой: задание остаётся «загружено» без файлов и без архива,
            // и повторное подтверждение ничего бы не запустило — задание закрываем, при подтверждении исследование скачается заново
            $dead = $J::findOne(['id' => $jobId, 'status' => $J::DONE]);
            if ($dead !== null) {
                if ($dead->dir !== null && $dead->dir !== '') {
                    \common\components\files\Dirs::remove((string) $dead->dir);
                }
                $dead->dir = null;
                $dead->status = $J::CANCELLED;
                $dead->error = Tr::src('подготовка архива отменена: публикация отменена');
                $dead->save(false);
            }
        }
        $ready = $A::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid, 'status' => $A::READY, 'upload_status' => $A::UP_DONE])->all();
        if ($ready === []) {
            return;
        }
        $days = max(0, (int) Yii::$app->settings->get('storage.unpublish_days'));
        if ($days === 0) {
            self::removeArchives($patient, $iuid, Tr::src('публикация отменена (storage.unpublish_days = 0)'));
            $J::updateAll(['status' => $J::CANCELLED, 'error' => Tr::store(Tr::src('архив удалён: публикация отменена'))], ['study_iuid' => $iuid, 'status' => $J::DONE]);

            return;
        }
        $limit = time() + 86400 * $days;
        foreach ($ready as $a) {
            if ($a->retention_state !== \common\components\retention\RetentionPolicy::STATE_PINNED && $a->expires_at !== null && (int) $a->expires_at <= $limit) {
                continue;
            }
            $a->expires_at = $limit;
            if ($a->retention_state === \common\components\retention\RetentionPolicy::STATE_PINNED) {
                $a->retention_state = null;
                $a->retention_at = null;
            }
            $a->save(false);
            \common\models\PatientEvent::study((int) $patient->id, $iuid, 'archive_retention', Tr::fmt('публикация отменена: срок хранения архива сокращён до {date}', ['date' => date('Y-m-d', $limit)]));
        }
    }

    /**
     * Публикацию вернули (исследование снова подтверждено): готовому архиву возвращается полный срок хранения по обычным правилам
     * (общий, принесённое пациентом, филиал), отсчёт — с этого момента. Более длинный срок, выставленный вручную, не сокращается.
     */
    public static function restoreRetention(Patient $patient, string $iuid): void
    {
        $A = \common\models\StudyArchive::class;
        $start = (string) Yii::$app->settings->get('storage.retention_start');
        foreach ($A::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid, 'status' => $A::READY, 'upload_status' => $A::UP_DONE, 'retention_state' => null])->all() as $a) {
            $days = \common\components\pacs\ArchiveUploadService::retentionDaysFor($a);
            $now = time();
            if ($days <= 0) {
                $full = null; // бессрочно по правилам
            } elseif ($start === 'upload' || $a->first_open_at !== null) {
                $full = $now + 86400 * $days;
            } else {
                $full = null; // срок начнётся с первого скачивания
            }
            if ($full !== null && $a->expires_at !== null && (int) $a->expires_at >= $full) {
                continue;
            }
            if ($full === null && $a->expires_at === null) {
                continue;
            }
            $a->expires_at = $full;
            $a->save(false);
            \common\models\PatientEvent::study((int) $patient->id, $iuid, 'archive_retention', Tr::fmt('публикация восстановлена: срок хранения архива возвращён ({term})', ['term' => $full === null ? ($days <= 0 ? Tr::src('бессрочно') : Tr::src('отсчёт с первой загрузки')) : Tr::fmt('до {date}', ['date' => date('Y-m-d', $full)])]));
        }
    }

    /**
     * Исследование подтвердили заново, а готовый архив уже лежит в хранилище: пациенту сразу «готово», и о новом появлении исследования надо сообщить
     * (SMS и email), как о первой публикации. Если архива ещё нет, уведомление уйдёт, когда он будет выгружен.
     */
    public static function notifyRepublished(Patient $patient, string $iuid, ?string $date): void
    {
        if (!(bool) Yii::$app->settings->get('notify.on_republish')) {
            return;
        }
        $A = \common\models\StudyArchive::class;
        $ready = $A::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid, 'status' => $A::READY, 'upload_status' => $A::UP_DONE, 'retention_state' => [null, 'pinned']])->orderBy(['id' => SORT_DESC])->one();
        if ($ready === null) {
            return;
        }
        $variant = base_convert((string) time(), 10, 36); // каждая повторная публикация — отдельное событие
        try {
            \common\components\sms\SmsQueue::studyReady($patient, $iuid, $variant);
        } catch (\Throwable $e) {
            Yii::warning('Очередь SMS: ' . $e->getMessage(), 'portal');
        }
        try {
            \common\components\email\EmailQueue::studyReady($patient, $iuid, $date, $variant, $ready->expires_at !== null ? (int) $ready->expires_at : null);
        } catch (\Throwable $e) {
            Yii::warning('Очередь писем: ' . $e->getMessage(), 'portal');
        }
    }

    /**
     * Что делать с уведомлением «исследование готово», когда архив выгружен: false — не отправлять; null — обычная (первая) отправка;
     * строка — метка повторной публикации (исследование подтверждено заново после уведомления: отдельное событие, уведомление уйдёт ещё раз).
     * Повторной считается выгрузка после нового подтверждения: оно позже последнего уведомления об этом исследовании.
     * Повторная выгрузка без нового подтверждения (администратор нажал «Выгрузить заново») пациента не уведомляет.
     */
    public static function uploadNoticeVariant(int $patientId, string $iuid)
    {
        $last = (int) \common\models\Notification::find()->where(['patient_id' => $patientId, 'ref_uid' => $iuid])->andWhere(['like', 'kind', 'ready', false])->max('created_at');
        if ($last === 0) {
            return null; // исследование ещё ни разу не объявлялось
        }
        $ap = \common\models\PatientStudyApproval::findOne(['patient_id' => $patientId, 'study_iuid' => $iuid]);
        if ($ap === null || (int) $ap->decided_at <= $last) {
            return false; // подтверждения после уведомления не было — обычная повторная выгрузка
        }

        return (bool) Yii::$app->settings->get('notify.on_republish') ? base_convert((string) time(), 10, 36) : false;
    }

    /** Удаляет архивы исследования: объект в хранилище, локальный файл, запись. @return int сколько архивов убрано */
    public static function removeArchives(Patient $patient, string $iuid, string $why): int
    {
        StudyTasks::cancel((int) $patient->id, $iuid, $why); // идущая задача архива больше не нужна
        $n = 0;
        foreach (self::archives($patient, $iuid) as $a) {
            \common\components\storage\StorageCheck::dropQuietly($a->storage_key, $a->storage_code);
            if ($a->path !== null && is_file((string) $a->path)) {
                @unlink((string) $a->path);
            }
            \common\models\PatientEvent::study((int) $patient->id, $iuid, 'archive_delete', Tr::fmt('архив удалён: {why}', ['why' => $why]));
            $a->remove($why);
            $n++;
        }
        if ($n > 0) {
            \common\models\PortalShare::closeAfterArchiveRemoved((int) $patient->id, $iuid);
        }

        return $n;
    }

    /** Все архивы исследования пациента (обычно один). @return \common\models\StudyArchive[] */
    public static function archives(Patient $patient, string $iuid): array
    {
        return \common\models\StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid])->all();
    }
}
