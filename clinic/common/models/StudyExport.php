<?php

declare(strict_types=1);

namespace common\models;

use yii\db\ActiveRecord;
use Medportal\Core\Models\User;

/**
 * Выгрузка исследований пациента для описания (spec/STUDY-EXPORT.md). Обрабатывает воркер study-export (StudyExportService).
 *
 * @property int $id
 * @property int $patient_id
 * @property int|null $task_id задача, которой сделана выгрузка (пакет medportal/tasks); пусто — прежний путь (задания скачивания)
 * @property int|null $created_by
 * @property int|null $recipient_id кому письмо
 * @property string|null $recipient_email
 * @property string|null $comment
 * @property string $status queued | packing | uploading | sent | error | expired | deleted | cancelled
 * @property int $attempts
 * @property int|null $retry_after
 * @property string|null $name имя архива на сервере
 * @property string|null $storage_code
 * @property int|null $size
 * @property string|null $link
 * @property string|null $mail_status sent | failed
 * @property string|null $mail_error
 * @property string|null $error
 * @property string|null $log
 * @property int $created_at
 * @property int|null $sent_at
 * @property int|null $expires_at
 * @property int|null $removed_at
 *
 * @property-read Patient $patient
 * @property-read StudyExportItem[] $items
 * @property-read StudyExportDocument[] $documents документы для врача (папка «Документы» архива)
 * @property-read User|null $creator
 * @property-read User|null $recipient
 */
class StudyExport extends ActiveRecord
{
    public const QUEUED = 'queued';     // ждёт скачивания исследований
    public const PACKING = 'packing';
    public const UPLOADING = 'uploading';
    public const SENT = 'sent';         // на сервере, письмо отправлено (или не удалось — mail_status)
    public const ERROR = 'error';
    public const EXPIRED = 'expired';   // удалено с сервера по сроку
    public const DELETED = 'deleted';   // удалено вручную
    public const CANCELLED = 'cancelled'; // отменено до отправки (кнопка «Отменить»)

    public static function tableName()
    {
        return '{{%study_export}}';
    }

    public function getPatient()
    {
        return $this->hasOne(Patient::class, ['id' => 'patient_id']);
    }

    public function getItems()
    {
        return $this->hasMany(StudyExportItem::class, ['export_id' => 'id'])->orderBy(['study_date' => SORT_DESC, 'id' => SORT_ASC]);
    }

    public function getDocuments()
    {
        return $this->hasMany(StudyExportDocument::class, ['export_id' => 'id'])->orderBy(['id' => SORT_ASC]);
    }

    /** Задача выгрузки (новый путь); null — прежний путь или задачу уже убрала уборка. */
    public function task(): ?\Medportal\Tasks\Models\Task
    {
        return $this->task_id && class_exists(\Medportal\Tasks\Models\Task::class) ? \Medportal\Tasks\Models\Task::findOne((int) $this->task_id) : null;
    }

    public function getCreator()
    {
        return $this->hasOne(User::class, ['id' => 'created_by']);
    }

    public function getRecipient()
    {
        return $this->hasOne(User::class, ['id' => 'recipient_id']);
    }

    /** Подпись статуса для «Мои выгрузки». */
    public function statusLabel(): string
    {
        return match ($this->status) {
            self::QUEUED => \Yii::t('medadmin', 'готовится'),
            self::PACKING => \Yii::t('medadmin', 'упаковывается'),
            self::UPLOADING => \Yii::t('medadmin', 'выгружается'),
            self::SENT => \Yii::t('medadmin', 'отправлено'),
            self::ERROR => \Yii::t('medadmin', 'ошибка'),
            self::EXPIRED => \Yii::t('medadmin', 'удалено по сроку'),
            self::DELETED => \Yii::t('medadmin', 'удалено'),
            self::CANCELLED => \Yii::t('medadmin', 'отменено'),
            default => $this->status,
        };
    }

    /** Ещё в работе (не готово и не ошибка). */
    public function busy(): bool
    {
        return in_array($this->status, [self::QUEUED, self::PACKING, self::UPLOADING], true);
    }
}
