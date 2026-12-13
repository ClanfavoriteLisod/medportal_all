<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Задание на скачивание исследования из PACS (очередь; ТЗ И-5, И-6, И-15).
 *
 * @property int $id
 * @property int|null $patient_id
 * @property string|null $pat_id ИД пациента в PACS (для подписи в списках; записывается при создании задания)
 * @property string|null $modality модальности исследования (CT, MR\SR…)
 * @property string|null $study_datetime дата и время исследования
 * @property string $study_iuid
 * @property string $profile профиль подготовки (PrepareProfile): portal — кабинет пациента, export — выгрузка для описания
 * @property string $status queued | running | downloaded | compressing | compressed | preparing | done | error | cancelled
 * @property int $attempts
 * @property int|null $retry_after
 * @property int|null $count_wait_at с какого момента задание ждёт, пока база PACS догонит число снимков (null — не ждёт)
 * @property int|null $receiver_id
 * @property int|null $pacs_server_id сервер PACS, с которого скачивается (null — выберет воркер при старте)
 * @property int $fallback_used запасной сервер уже пробовали
 * @property string|null $dir
 * @property int|null $files_expected
 * @property int|null $files_got
 * @property int|null $bytes
 * @property string|null $error
 * @property string|null $warning предупреждение: исследование принято без служебных объектов, которые PACS не отдал («SR: 2, PR: 1»)
 * @property string|null $log
 * @property int|null $created_by
 * @property int $created_at
 * @property int|null $started_at
 * @property int|null $finished_at
 * @property int|null $compress_done сжатие: файлов обработано
 * @property int|null $compress_total сжатие: файлов всего
 * @property int|null $compress_before сжатие: байт до
 * @property int|null $compress_after сжатие: байт после
 * @property int $compress_attempts
 * @property int|null $compress_retry_after
 * @property int|null $compress_started_at
 * @property int|null $compress_finished_at
 * @property string|null $compress_engine
 * @property string|null $compress_log
 * @property int|null $prepare_done подготовка просмотра: кадров обработано
 * @property int|null $prepare_total подготовка просмотра: кадров всего
 * @property int $prepare_attempts
 * @property int|null $prepare_retry_after
 * @property int|null $prepare_started_at
 * @property int|null $prepare_finished_at
 * @property string|null $prepare_log
 */
class PacsDownloadJob extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['error']);

        return parent::beforeSave($insert);
    }

    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    /** Скачано, ждёт сжатия (воркер pacs-compress). */
    public const DOWNLOADED = 'downloaded';
    public const COMPRESSING = 'compressing';
    /** Сжатие закончено (или выключено): ждёт подготовки DICOMDIR и просмотрщика (воркер pacs-prepare). */
    public const COMPRESSED = 'compressed';
    public const PREPARING = 'preparing';
    public const DONE = 'done';
    public const ERROR = 'error';
    public const CANCELLED = 'cancelled';

    public static function tableName()
    {
        return '{{%pacs_download_job}}';
    }

    /** Предупреждение для показа в кабинете («Не получены SR: 2, PR: 1…»); пустая строка — предупреждения нет. */
    public function warningText(): string
    {
        return $this->warning === null || $this->warning === '' ? '' : \Yii::t('medadmin', 'PACS не отдал служебные объекты ({list}); снимки получены полностью.', ['list' => $this->warning]);
    }

    public static function statusLabels(): array
    {
        return [self::QUEUED => \Yii::t('medadmin', 'в очереди'), self::RUNNING => \Yii::t('medadmin', 'загружается'), self::DOWNLOADED => \Yii::t('medadmin', 'ждёт сжатия'), self::COMPRESSING => \Yii::t('medadmin', 'сжимается'), self::COMPRESSED => \Yii::t('medadmin', 'ждёт подготовки'), self::PREPARING => \Yii::t('medadmin', 'готовится просмотр'), self::DONE => \Yii::t('medadmin', 'загружено'), self::ERROR => \Yii::t('medadmin', 'ошибка'), self::CANCELLED => \Yii::t('medadmin', 'отменено')];
    }

    /**
     * Ставит исследование в очередь. Если по нему уже есть задание того же профиля «в очереди»/«скачивается»/«ждёт сжатия»/«сжимается»/«скачано» —
     * второе не создаётся. Профиль (PrepareProfile): portal — кабинет пациента, export — выгрузка для описания.
     */
    public static function enqueue(string $studyIuid, ?int $patientId, ?int $userId, ?int $serverId = null, ?array $study = null, string $profile = \common\components\pacs\PrepareProfile::PORTAL): self
    {
        $existing = static::find()->where(['study_iuid' => $studyIuid, 'profile' => $profile, 'status' => [self::QUEUED, self::RUNNING, self::DOWNLOADED, self::COMPRESSING, self::COMPRESSED, self::PREPARING, self::DONE]])->orderBy(['id' => SORT_DESC])->one();
        if ($existing !== null && $existing->status === self::DONE && ($existing->dir === null || $existing->dir === '') && ($profile !== \common\components\pacs\PrepareProfile::PORTAL || !StudyArchive::find()->where(['job_id' => $existing->id])->exists())) {
            // скачано, но файлов уже нет и архива нет (его убрали при отмене публикации): повторно использовать нечего — скачиваем заново
            $existing->status = self::CANCELLED;
            $existing->error = \common\components\i18n\Tr::src('подготовка архива отменена: публикация отменена');
            $existing->save(false);
            $existing = null;
        }
        if ($existing !== null) {
            return $existing;
        }
        $job = new static(['study_iuid' => $studyIuid, 'profile' => $profile, 'patient_id' => $patientId, 'status' => self::QUEUED, 'attempts' => 0, 'created_by' => $userId, 'created_at' => time(), 'pacs_server_id' => $serverId]);
        $job->fillStudyInfo($study);
        $job->save(false);

        return $job;
    }

    /**
     * Записывает в задание данные для подписи: ИД пациента в PACS, модальности, дату исследования (из строки исследования PACS: pat_id, mods_in_study,
     * study_datetime). Заполняет только пустое; не сохраняет.
     *
     * @param array<string,mixed>|null $study
     */
    public function fillStudyInfo(?array $study): void
    {
        if ($study === null) {
            return;
        }
        if (($this->pat_id === null || $this->pat_id === '') && !empty($study['pat_id'])) {
            $this->pat_id = mb_substr((string) $study['pat_id'], 0, 64);
        }
        if (($this->modality === null || $this->modality === '') && !empty($study['mods_in_study'])) {
            $this->modality = mb_substr(trim((string) $study['mods_in_study']), 0, 64);
        }
        if ($this->study_datetime === null && !empty($study['study_datetime'])) {
            $this->study_datetime = substr((string) $study['study_datetime'], 0, 19);
        }
        if ($this->files_expected === null && (int) ($study['num_instances'] ?? 0) > 0) {
            $this->files_expected = (int) $study['num_instances']; // сколько снимков — известно из PACS сразу (скачивание уточнит): ход по объёму с самого начала
        }
    }

    /** Повторить задание вручную (ошибка или отмена): сбрасывает счётчик попыток. */
    public function requeue(): void
    {
        $resume = $this->resumeStatus();
        if ($resume !== null) {
            // сбой или отмена были после скачивания: файлы на месте, повторяем только этап, на котором остановились
            if ($resume === self::DOWNLOADED) {
                $this->compress_attempts = 0;
                $this->compress_retry_after = null;
            }
            $this->resetPrepare();
            $this->status = $resume;
            $this->error = null;
            $this->save(false);

            return;
        }
        $this->resetPrepare();
        $this->compress_done = $this->compress_total = $this->compress_before = $this->compress_after = null;
        $this->compress_attempts = 0;
        $this->compress_retry_after = $this->compress_started_at = $this->compress_finished_at = null;
        $this->compress_engine = $this->compress_log = null;
        $this->status = self::QUEUED;
        $this->attempts = 0;
        $this->count_wait_at = null;
        $this->retry_after = null;
        $this->error = null;
        $this->receiver_id = null;
        $this->pacs_server_id = null; // сервер выберется заново (первый по порядку, где исследование есть)
        $this->fallback_used = 0;
        $this->save(false);
        StudyArchive::purgeForJob((int) $this->id); // исследование скачивается и упаковывается заново
    }

    /**
     * Статус, с которого можно продолжить после ошибки или отмены, не скачивая заново: «ждёт подготовки» (остановились на подготовке просмотра),
     * «ждёт сжатия» (на сжатии) или null — скачанных файлов нет либо остановились на скачивании.
     */
    public function resumeStatus(): ?string
    {
        if (!in_array($this->status, [self::ERROR, self::CANCELLED], true) || $this->dir === null || !is_dir($this->dir . '/DICOM')) {
            return null;
        }
        if ((int) $this->prepare_attempts > 0) {
            return self::COMPRESSED;
        }

        return (int) $this->compress_attempts > 0 ? self::DOWNLOADED : null;
    }

    /** Удалить с диска скачанные файлы задания (при отмене они не нужны) и забыть папку: повтор после отмены качает исследование заново. Не сохраняет. */
    public function discardFiles(): void
    {
        if ($this->dir !== null && $this->dir !== '') {
            \common\components\files\Dirs::remove((string) $this->dir);
        }
        $this->dir = null;
    }

    /** Сбросить счётчики и журнал этапа подготовки (перед повтором или новым прогоном). */
    public function resetPrepare(): void
    {
        $this->prepare_done = $this->prepare_total = $this->prepare_retry_after = $this->prepare_started_at = $this->prepare_finished_at = $this->prepare_log = null;
        $this->prepare_attempts = 0;
    }

    /** Последние задания кабинета пациента (профиль portal) по исследованиям: study_iuid => задание. */
    public static function latestFor(array $iuids): array
    {
        if ($iuids === []) {
            return [];
        }
        $out = [];
        foreach (static::find()->where(['study_iuid' => array_values($iuids), 'profile' => \common\components\pacs\PrepareProfile::PORTAL])->orderBy(['id' => SORT_ASC])->all() as $j) {
            $out[$j->study_iuid] = $j; // последнее по id перезапишет раннее
        }

        return $out;
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        if (!$insert) {
            \common\components\notify\StaffEvents::jobSaved($this, $changedAttributes); // уведомление сотрудникам об ошибке
        }
    }
}
