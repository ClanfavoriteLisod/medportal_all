<?php

namespace common\models;

use common\components\pacs\ArchivePassword;
use common\components\security\SecretBox;
use yii\db\ActiveRecord;

/**
 * Защищённый архив исследования (ZIP с паролем).
 *
 * @property int $id
 * @property int|null $job_id задание скачивания (прежний путь); пусто — архив делается задачей
 * @property int|null $task_id задача «Выгрузка подтверждённого исследования» (пакет medportal/tasks, spec/TASKS.md); пусто — прежний путь (archive-builder, archive-upload)
 * @property int|null $patient_id
 * @property string $study_iuid
 * @property string|null $name имя файла без расширения
 * @property string|null $path
 * @property int|null $size
 * @property string|null $password зашифрован (SecretBox)
 * @property string|null $encryption aes256 | zipcrypto
 * @property string $status queued | running | ready | error
 * @property int $attempts
 * @property int|null $retry_after
 * @property string|null $error
 * @property string|null $log
 * @property int $created_at
 * @property int|null $started_at
 * @property int|null $finished_at
 * @property string|null $storage_key ключ объекта в хранилище «данные»
 * @property string|null $storage_code код профиля хранилища, в которое выгружен (пусто — прежнее, из файла настроек)
 * @property string|null $sha256
 * @property string $upload_status pending | uploading | uploaded | error
 * @property int $upload_attempts
 * @property int|null $upload_retry_after
 * @property string|null $upload_error
 * @property int|null $uploaded_at
 * @property int|null $expires_at конец срока хранения копии в хранилище
 * @property int|null $progress ход упаковки, %
 * @property int|null $upload_progress ход выгрузки в хранилище, %
 * @property int $local_deleted локальный файл удалён после выгрузки
 * @property string|null $retention_state NULL — хранится; hidden — скрыто от пациента по сроку; deleted — удалено из хранилища по сроку; pinned — бессрочно (администратор)
 * @property int|null $retention_at когда перешло в retention_state
 * @property int $extended_count сколько раз срок продлён автоматически
 * @property int $open_count сколько раз пациент скачал/открыл (по событиям портала)
 * @property int|null $first_open_at
 * @property int|null $last_open_at
 * @property string $origin clinic | patient | branch — происхождение исследования (определяет срок хранения, О-5)
 * @property int|null $branch_id подразделение, если origin = branch
 */
class StudyArchive extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['error', 'upload_error']);

        return parent::beforeSave($insert);
    }

    public const QUEUED = 'queued';
    public const RUNNING = 'running';
    public const READY = 'ready';
    public const ERROR = 'error';

    public const UP_PENDING = 'pending';
    public const UP_RUNNING = 'uploading';
    public const UP_DONE = 'uploaded';
    public const UP_ERROR = 'error';

    /**
     * Последний архив каждого исследования пациента (study_iuid → архив) — для карточки одним запросом вместо запроса на исследование.
     * В веб-запросе запоминается (сбрасывается при сохранении архива); в консоли и воркерах — всегда заново.
     *
     * @return array<string, self>
     */
    public static function latestByStudy(int $patientId): array
    {
        $memo = \Yii::$app instanceof \yii\web\Application;
        if ($memo && isset(self::$latest[$patientId])) {
            return self::$latest[$patientId];
        }
        $out = [];
        foreach (static::find()->where(['patient_id' => $patientId])->orderBy(['id' => SORT_ASC])->all() as $a) {
            $out[(string) $a->study_iuid] = $a; // по возрастанию ИД — остаётся последний
        }

        return $memo ? self::$latest[$patientId] = $out : $out;
    }

    /** @var array<int, array<string, self>> */
    private static array $latest = [];

    public static function tableName()
    {
        return '{{%study_archive}}';
    }

    public static function statusLabels(): array
    {
        return [self::QUEUED => \Yii::t('medadmin', 'в очереди'), self::RUNNING => \Yii::t('medadmin', 'упаковывается'), self::READY => \Yii::t('medadmin', 'готов'), self::ERROR => \Yii::t('medadmin', 'ошибка')];
    }

    public static function uploadLabels(): array
    {
        return [self::UP_PENDING => \Yii::t('medadmin', 'ждёт выгрузки'), self::UP_RUNNING => \Yii::t('medadmin', 'выгружается'), self::UP_DONE => \Yii::t('medadmin', 'в облаке'), self::UP_ERROR => \Yii::t('medadmin', 'ошибка выгрузки')];
    }

    /** Расшифрованный пароль архива; null, если не задан. */
    public function plainPassword(): ?string
    {
        return SecretBox::decrypt($this->password);
    }

    /** Задача, которой делается архив (пакет medportal/tasks); null — прежний путь или задача уже убрана уборкой. */
    public function task(): ?\Medportal\Tasks\Models\Task
    {
        return $this->task_id && class_exists(\Medportal\Tasks\Models\Task::class) ? \Medportal\Tasks\Models\Task::findOne((int) $this->task_id) : null;
    }

    /** Создаёт запись архива для скачанного задания (пароль генерируется один раз и хранится зашифрованным). */
    public static function createFor(PacsDownloadJob $job, int $passwordLength): self
    {
        $a = new static([
            'job_id' => $job->id, 'patient_id' => $job->patient_id, 'study_iuid' => $job->study_iuid,
            'status' => self::QUEUED, 'attempts' => 0, 'created_at' => time(),
        ]);
        $a->password = SecretBox::encrypt(ArchivePassword::generate($passwordLength));
        $a->save(false);

        return $a;
    }

    /** Архивы по заданиям: job_id => архив. */
    public static function forJobs(array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }
        $out = [];
        foreach (static::find()->where(['job_id' => array_values($jobIds)])->all() as $a) {
            $out[(int) $a->job_id] = $a;
        }

        return $out;
    }

    /** Удалить архив задания (запись и файл): при повторном скачивании исследования старый архив не нужен. */
    public static function purgeForJob(int $jobId): void
    {
        $a = static::findOne(['job_id' => $jobId]);
        if ($a === null) {
            return;
        }
        if ($a->path !== null && is_file($a->path)) {
            @unlink($a->path);
        }
        $a->remove(\common\components\i18n\Tr::src('исследование скачивается и упаковывается заново'));
    }

    /** Удалить запись архива, оставив след в истории воркеров (файлы и объект в хранилище убирает вызывающий). */
    public function remove(string $why): void
    {
        try {
            $log = new HistoryWorkerArchive([
                'archive_id' => (int) $this->id, 'job_id' => $this->job_id, 'patient_id' => $this->patient_id, 'study_iuid' => (string) $this->study_iuid, 'name' => $this->name,
                'size' => $this->size, 'status' => (string) $this->status, 'upload_status' => (string) $this->upload_status, 'error' => $this->error, 'upload_error' => $this->upload_error,
                'created_at' => (int) $this->created_at, 'finished_at' => $this->finished_at, 'uploaded_at' => $this->uploaded_at, 'removed_at' => time(), 'reason' => mb_substr($why, 0, 250),
            ]);
            $log->save(false);
        } catch (\Throwable $e) {
            \Yii::warning('История архива не записана: ' . $e->getMessage(), 'archive'); // не мешаем удалению
        }
        $this->delete();
    }

    public function afterSave($insert, $changedAttributes)
    {
        parent::afterSave($insert, $changedAttributes);
        self::$latest = [];
        \common\components\notify\StaffEvents::archiveSaved($this, $insert ? ['status' => null, 'upload_status' => null] : $changedAttributes); // уведомления сотрудникам
    }
}
