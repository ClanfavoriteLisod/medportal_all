<?php

namespace common\models;

use common\components\upload\UploadStatus;
use yii\db\ActiveRecord;

/**
 * Отправка пациента (исследование ZIP или документ). Файл лежит в хранилище «буфер» (storage_code — профиль), статус ведёт клиника.
 *
 * @property int $id
 * @property string $upload_uid
 * @property int $patient_id
 * @property string $kind study | document
 * @property string $status см. UploadStatus
 * @property string $filename имя файла для показа (в ключ хранилища не попадает)
 * @property int $size заявленный размер
 * @property string $content_type
 * @property string $storage_key
 * @property string|null $storage_code
 * @property string|null $doc_type тип документа (discharge|prescription|conclusion|other)
 * @property string|null $doc_date дата документа или исследования
 * @property string|null $comment комментарий пациента
 * @property string|null $modality модальность исследования (необязательно)
 * @property string|null $clinic_name клиника, где проводилось исследование (необязательно)
 * @property string|null $reason_code password_required — пациент может указать пароль архива и отправить на повторную проверку
 * @property string|null $reason причина отказа (видна пациенту)
 * @property string|null $archive_password пароль архива, зашифрован (SecretBox); стирается, когда клиника забрала отправку
 * @property string|null $multipart_id идентификатор загрузки по частям в хранилище (большой ZIP с докачкой), пока файл не собран
 * @property int|null $part_size размер части при загрузке по частям, байт
 * @property int $expires_at до какого времени действует форма загрузки (для загрузки по частям — до какого можно продолжить)
 * @property int|null $uploaded_at
 * @property int $created_at
 * @property int $updated_at
 */
class PatientUpload extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient_upload}}';
    }

    /** Показатели пациента для лимитов: заявок за сутки, нерассмотренных, повтор того же файла за сутки. @return array{today:int,open:int,recent_same:bool} */
    public static function stats(int $patientId, int $now, string $filename, int $size): array
    {
        $day = static::find()->where(['patient_id' => $patientId])->andWhere(['>=', 'created_at', $now - 86400]);
        $open = static::find()->where(['patient_id' => $patientId, 'status' => UploadStatus::OPEN])->andWhere(['or', ['<>', 'status', UploadStatus::CREATED], ['>', 'expires_at', $now]]);

        return [
            'today' => (int) (clone $day)->count(),
            'open' => (int) $open->count(),
            'recent_same' => (clone $day)->andWhere(['filename' => $filename, 'size' => $size])->andWhere(['not in', 'status', [UploadStatus::FAILED, UploadStatus::CANCELLED, UploadStatus::REJECTED]])->exists(),
        ];
    }

    /** Подпись состояния на языке пациента. */
    public function statusLabel(): string
    {
        return UploadStatus::labelsPatient()[$this->status] ?? $this->status;
    }
}
