<?php
// namespace common\models

declare(strict_types=1);

namespace common\models;

use Yii;
use yii\db\ActiveRecord;

/**
 * Запись видео процедуры (spec/MODULES.md, 7.2): файл из общей папки (источник), привязанный к пациенту вручную в окне «Додати відео».
 * Путь: queued → copying → copied → preparing → prepared → uploading → review | published (→ hidden); ошибка — failed; удалена — deleted.
 * copied/prepared — шаг сделан, запись ждёт следующего воркера.
 * Копирует, готовит и выгружает воркер (шаг 4); исходник в общей папке не меняется никогда.
 *
 * @property int $id
 * @property string $uid
 * @property int $patient_id
 * @property int|null $task_id задача обработки (пакет medportal/tasks); пусто — прежний путь (воркеры video-copy/prepare/upload)
 * @property int|null $source_id
 * @property string $source_path путь файла относительно источника (последний известный)
 * @property int $size
 * @property string $fingerprint размер + sha1 первых и последних 4 МБ: тот же файл, даже если папку переименовали
 * @property int|null $recorded_at
 * @property string $title
 * @property int|null $doctor_id
 * @property string|null $comment
 * @property bool $mute прибрать звук
 * @property string $status
 * @property string|null $local_path
 * @property string|null $storage_code
 * @property string|null $storage_key
 * @property string|null $poster_key
 * @property int|null $duration секунд
 * @property int|null $width
 * @property int|null $height
 * @property int|null $published_by
 * @property int|null $published_at
 * @property int|null $expires_at срок хранения копии в облаке (null — бессрочно или ещё не опубликовано)
 * @property string|null $retention_state null | hidden (скрыто по сроку) | deleted (удалено по сроку) | pinned (бессрочно)
 * @property int|null $retention_at
 * @property int $extended_count
 * @property int $open_count сколько раз пациент смотрел или скачивал
 * @property int|null $first_open_at
 * @property int|null $last_open_at
 * @property string|null $error
 * @property int $attempts попыток текущего шага
 * @property int|null $retry_after повтор не раньше
 * @property int|null $progress ход копирования/выгрузки, %
 * @property int|null $purged_at удалённая запись убрана с сервера и из облака
 * @property int|null $created_by
 * @property int $created_at
 * @property int $updated_at
 * @property int|null $deleted_at
 * @property int|null $deleted_by
 *
 * @property-read Patient $patient
 * @property-read VideoSource|null $source
 * @property-read User|null $doctor
 * @property-read User|null $creator
 */
class VideoRecord extends ActiveRecord
{
    public const QUEUED = 'queued';
    public const COPYING = 'copying';
    public const COPIED = 'copied';
    public const PREPARING = 'preparing';
    public const PREPARED = 'prepared';
    public const UPLOADING = 'uploading';
    public const REVIEW = 'review';
    public const PUBLISHED = 'published';
    public const HIDDEN = 'hidden';
    public const FAILED = 'failed';
    public const DELETED = 'deleted';
    /** Срок хранения истёк: копия в облаке удалена (исходник в общей папке не трогается). */
    public const EXPIRED = 'expired';

    /** Ещё в работе у воркеров. */
    public const ACTIVE = [self::QUEUED, self::COPYING, self::COPIED, self::PREPARING, self::PREPARED, self::UPLOADING];

    public static function tableName(): string
    {
        return '{{%video_record}}';
    }

    public function behaviors(): array
    {
        return [\yii\behaviors\TimestampBehavior::class];
    }

    public function getPatient()
    {
        return $this->hasOne(Patient::class, ['id' => 'patient_id']);
    }

    public function getSource()
    {
        return $this->hasOne(VideoSource::class, ['id' => 'source_id']);
    }

    public function getDoctor()
    {
        return $this->hasOne(User::class, ['id' => 'doctor_id']);
    }

    public function getCreator()
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }

    /** @return array<string,string> статус => подпись (кабинет) */
    public static function statusLabels(): array
    {
        return [
            self::QUEUED => Yii::t('medadmin', 'в очереди'),
            self::COPYING => Yii::t('medadmin', 'копируется'),
            self::COPIED => Yii::t('medadmin', 'ждёт подготовки'),
            self::PREPARING => Yii::t('medadmin', 'подготовка'),
            self::PREPARED => Yii::t('medadmin', 'ждёт выгрузки'),
            self::UPLOADING => Yii::t('medadmin', 'выгрузка'),
            self::REVIEW => Yii::t('medadmin', 'на проверке'),
            self::PUBLISHED => Yii::t('medadmin', 'опубликовано'),
            self::HIDDEN => Yii::t('medadmin', 'скрыто'),
            self::FAILED => Yii::t('medadmin', 'ошибка'),
            self::DELETED => Yii::t('medadmin', 'удалено'),
            self::EXPIRED => Yii::t('medadmin', 'удалено по сроку хранения'),
        ];
    }

    /** Цвет значка статуса (bootstrap). */
    public function statusTone(): string
    {
        return match ($this->status) {
            self::PUBLISHED => 'success',
            self::REVIEW => 'warning',
            self::FAILED => 'danger',
            self::HIDDEN, self::DELETED, self::EXPIRED => 'secondary',
            default => 'info',
        };
    }

    public function statusLabel(): string
    {
        return self::statusLabels()[$this->status] ?? $this->status;
    }

    /** @return int[] документы пациента, прикреплённые к видео */
    public function documentIds(): array
    {
        return array_map('intval', (new \yii\db\Query())->select('document_id')->from('{{%video_document}}')->where(['video_id' => $this->id])->column(static::getDb()));
    }

    /** Задача обработки (новый путь); null — прежний путь или задачу уже убрала уборка. */
    public function task(): ?\Medportal\Tasks\Models\Task
    {
        return $this->task_id && class_exists(\Medportal\Tasks\Models\Task::class) ? \Medportal\Tasks\Models\Task::findOne((int) $this->task_id) : null;
    }

    /** Рабочая папка записи на диске данных клиники: копия исходника, готовый MP4, обложка. */
    public function workDir(): string
    {
        return \common\components\storage\DataRoot::sub('video') . '/' . $this->uid;
    }

    /** Не удалённые записи. */
    public static function alive(): \yii\db\ActiveQuery
    {
        return self::find()->andWhere(['<>', '{{%video_record}}.status', self::DELETED]);
    }
}
