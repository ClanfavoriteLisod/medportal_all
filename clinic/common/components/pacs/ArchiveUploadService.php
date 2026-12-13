<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\i18n\Tr;
use common\components\mis\CharsetFix;
use common\components\storage\StorageException;
use common\components\storage\StorageInterface;
use common\models\StudyArchive;
use Yii;

/**
 * Выгрузка готового архива в хранилище «данные» (S3 или локальное; ТЗ О-2, Син-7, О-5): putFile (для S3 — multipart с повтором частей), затем
 * сверка размера объекта с локальным файлом. После успеха: срок хранения копии (storage.retention_days — либо свой срок для принесённых пациентом исследований и исследований филиалов — от выгрузки либо от первого скачивания —
 * storage.retention_start) и, по настройке, удаление локального файла. Сбой — повтор с нарастающей паузой.
 */
class ArchiveUploadService
{
    /** Конец срока хранения копии: от выгрузки — now + дни; от первого скачивания — пока null (проставит выдача ссылки); 0 дней — бессрочно. */
    public static function expiresAt(int $now, int $days, string $retentionStart): ?int
    {
        if ($days <= 0 || $retentionStart !== 'upload') {
            return null;
        }

        return $now + $days * 86400;
    }

    /**
     * Срок хранения архива в днях с учётом происхождения исследования (основная клиника / принесено пациентом / филиал, О-5).
     * Происхождение запоминается в архиве при выгрузке; у старых записей оно «clinic» — общий срок.
     */
    public static function retentionDaysFor(StudyArchive $a): int
    {
        $s = Yii::$app->settings;

        return \common\components\retention\RetentionPolicy::archiveRetentionDays((string) $a->origin, [
            'storage_days' => (int) $s->get('storage.retention_days'),
            'external_mode' => (string) $s->get('storage.retention_external_mode'),
            'external_days' => (int) $s->get('storage.retention_external_days'),
            'branch_mode' => (string) $s->get('storage.retention_branch_mode'),
            'branch_days' => (int) $s->get('storage.retention_branch_days'),
        ]);
    }

    /** Срок хранения копии истёк (null — бессрочно или ещё не начался). */
    public static function isExpired(?int $expiresAt, int $now): bool
    {
        return $expiresAt !== null && $expiresAt <= $now;
    }

    /**
     * Кладёт файл и проверяет, что объект в хранилище того же размера. Не знает про базу: проверяется на любом StorageInterface.
     *
     * @return array{sha256:string,size:int}
     * @throws StorageException
     */
    public static function transfer(StorageInterface $storage, string $key, string $path, ?callable $onProgress = null): array
    {
        $size = @filesize($path);
        if ($size === false || !is_file($path)) {
            throw new PermanentFailure("Локального файла архива нет: $path");
        }
        $sha = $storage->putFile($key, $path, ['contentType' => 'application/zip'] + ($onProgress !== null ? ['onProgress' => $onProgress] : []));
        if (!$storage->exists($key)) {
            throw new StorageException("После выгрузки объект не найден в хранилище: $key");
        }
        $remote = $storage->size($key);
        if ($remote !== (int) $size) {
            $storage->delete($key); // неполный объект не оставляем
            throw new StorageException("Размер объекта в хранилище ($remote) не совпал с локальным файлом ($size): выгрузка повторится.");
        }

        return ['sha256' => $sha, 'size' => (int) $size];
    }

    /** Ключ объекта: patient/<ИД в МИС>/study/<имя>.zip (имя содержит случайный суффикс, ключ не угадывается). */
    public static function archiveKey(StudyArchive $a): string
    {
        $p = $a->patient_id !== null ? \common\models\Patient::findOne((int) $a->patient_id) : null;

        return \common\components\document\StorageKeys::archive($p?->moid, (int) $a->patient_id, (string) $a->name);
    }

    /**
     * Выгрузить готовый архив в хранилище назначения «Архивы исследований» и сверить размер; записать ключ, хранилище, срок хранения
     * (по происхождению исследования), по настройке удалить локальный файл. Сохраняет архив. Сбой — исключение (PermanentFailure — не повторять).
     * Общее для прежнего воркера archive-upload и шага задачи archive.upload.
     *
     * @param callable(int):void $onProgress процент выгрузки
     */
    public static function upload(StudyArchive $a, callable $onProgress): void
    {
        $key = $a->storage_key ?: self::archiveKey($a);
        StudyArchive::updateAll(['upload_progress' => 0], ['id' => $a->id]);
        $code = \common\components\storage\StorageRegistry::codeForUpload('study'); // новые выгрузки — в хранилище назначения «Архивы исследований»; запись запомнит его
        $r = self::transfer(\common\components\storage\StorageRegistry::forCode($code), $key, (string) $a->path, $onProgress);
        if (!StudyArchive::find()->where(['id' => $a->id])->exists()) { // публикацию отменили во время выгрузки: объект не нужен, убираем из хранилища
            \common\components\storage\StorageCheck::dropQuietly($key, $code);
            throw new PermanentFailure(Tr::src('Публикация отменена: архив не нужен.'));
        }
        $a->upload_progress = 100;
        $now = time();
        $settings = Yii::$app->settings;
        $a->storage_key = $key;
        $a->storage_code = $code;
        $a->sha256 = $r['sha256'];
        $a->uploaded_at = $now;
        if ($a->patient_id !== null) { // происхождение исследования определяет срок хранения (основная клиника / принесено пациентом / филиал)
            $o = \common\components\retention\StudyOrigin::forStudy((int) $a->patient_id, (string) $a->study_iuid);
            $a->origin = $o['origin'];
            $a->branch_id = $o['branch_id'];
        }
        $a->expires_at = self::expiresAt($now, self::retentionDaysFor($a), (string) $settings->get('storage.retention_start'));
        $a->retention_state = null; // новая выгрузка — срок хранения начинается заново
        $a->retention_at = null;
        $a->extended_count = 0;
        $a->upload_status = StudyArchive::UP_DONE;
        $a->upload_error = null;
        $a->upload_retry_after = null;
        if ((bool) $settings->get('archive.delete_local_after_upload') && is_file((string) $a->path)) {
            @unlink((string) $a->path);
            $a->local_deleted = 1;
        }
        $a->save(false);
    }

    /**
     * Архив выгружен: команда порталу (кнопка скачивания и пароль), гостевая ссылка и, если положено, SMS и письмо «исследование готово».
     * Сбои очередей пишутся в журнал и не мешают. @return bool команда порталу поставлена
     */
    public static function announce(StudyArchive $a): bool
    {
        try {
            if (!\common\components\sync\PortalPublisher::archiveReady($a)) {
                return false;
            }
        } catch (\Throwable $e) {
            Yii::warning('Очередь портала: ' . $e->getMessage(), 'portal');

            return false;
        }
        $variant = StudyPublication::uploadNoticeVariant((int) $a->patient_id, (string) $a->study_iuid); // false — не уведомлять; строка — исследование подтверждено заново
        if ($variant === false) {
            return true;
        }
        $patient = \common\models\Patient::findOne((int) $a->patient_id);
        try {
            \common\components\sms\SmsQueue::studyReady($patient, (string) $a->study_iuid, $variant); // SMS «на портале есть новое»
        } catch (\Throwable $e) {
            Yii::warning('Очередь SMS: ' . $e->getMessage(), 'portal');
        }
        try {
            \common\components\email\EmailQueue::studyReady($patient, (string) $a->study_iuid, \common\models\PatientStudyApproval::findOne(['patient_id' => $a->patient_id, 'study_iuid' => $a->study_iuid])?->study_datetime, $variant, $a->expires_at !== null ? (int) $a->expires_at : null); // и письмо
        } catch (\Throwable $e) {
            Yii::warning('Очередь писем: ' . $e->getMessage(), 'portal');
        }

        return true;
    }

    public function run(StudyArchive $a): string
    {
        $a->upload_status = StudyArchive::UP_RUNNING;
        $a->upload_attempts = (int) $a->upload_attempts + 1;
        $a->save(false);
        try {
            $last = [0, 0.0];
            self::upload($a, function (int $pct) use ($a, &$last): void {
                if ($pct !== $last[0] && microtime(true) - $last[1] >= 2.0) {
                    $last = [$pct, microtime(true)];
                    StudyArchive::updateAll(['upload_progress' => $pct], ['id' => $a->id]);
                }
            });
            self::announce($a);
        } catch (\Throwable $e) {
            $a->upload_error = CharsetFix::scrub(mb_strimwidth($e->getMessage(), 0, 1000, '…'));
            $max = max(1, (int) Yii::$app->settings->get('archive.upload_attempts'));
            if (!($e instanceof PermanentFailure) && (int) $a->upload_attempts < $max) {
                $a->upload_status = StudyArchive::UP_PENDING;
                $a->upload_retry_after = time() + \common\components\worker\JobLog::retryDelay((int) $a->upload_attempts);
            } else {
                $a->upload_status = StudyArchive::UP_ERROR;
            }
        } finally {
            $a->save(false);
        }

        return (string) $a->upload_status;
    }
}
