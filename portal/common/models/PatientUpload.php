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
    /**
     * Из каких состояний портала допустим переход. Решения мед.администратора (рассматривает / принято / перенесено / отклонено) клиника передаёт порталу
     * не каждое, а текущее: пока воркер не успел отправить, администратор мог принять, отклонить и вернуть на рассмотрение. Поэтому между этими четырьмя
     * состояниями допустим любой переход; устаревшее сообщение отсекает не порядок, а то, что пациент отменил отправку или она уже в другой ветке.
     */
    private const DECISIONS = [UploadStatus::REVIEW, UploadStatus::ACCEPTED, UploadStatus::DONE, UploadStatus::REJECTED];
    private const FROM = [
        UploadStatus::CHECKING => [UploadStatus::UPLOADED, UploadStatus::CHECKING],
        UploadStatus::REVIEW => [UploadStatus::UPLOADED, UploadStatus::CHECKING, ...self::DECISIONS],
        UploadStatus::ACCEPTED => [UploadStatus::UPLOADED, UploadStatus::CHECKING, ...self::DECISIONS],
        UploadStatus::DONE => [UploadStatus::UPLOADED, UploadStatus::CHECKING, ...self::DECISIONS],
        UploadStatus::REJECTED => [UploadStatus::UPLOADED, UploadStatus::CHECKING, ...self::DECISIONS],
        UploadStatus::DUPLICATE => [UploadStatus::UPLOADED, UploadStatus::CHECKING, UploadStatus::DUPLICATE],
        UploadStatus::FAILED => [UploadStatus::UPLOADED, UploadStatus::CHECKING, UploadStatus::FAILED],
    ];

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

    /**
     * Состояние от клиники (команда intake.file.status, пакет portal-intake): применить, если не устарело.
     *
     * @param array{uid:string,status:string,reason?:string|null,code?:string|null} $d
     * @return string applied | unchanged | ignored
     */
    public static function applyStatus(array $d): string
    {
        $u = self::findOne(['upload_uid' => $d['uid']]);
        if ($u === null) {
            return 'ignored'; // портал такой отправки не знает (пациент удалён) — не ошибка
        }
        if ($u->status === $d['status']) {
            if ($d['status'] === UploadStatus::REJECTED && ($u->reason_code ?? null) !== ($d['code'] ?? null)) { // отказ остался, но исправить уже нельзя (файл убран по сроку)
                $u->reason_code = $d['code'] ?? null;
                $u->reason = $d['reason'] ?? $u->reason;
                $u->updated_at = time();
                $u->save(false);

                return 'applied';
            }

            return 'unchanged';
        }
        if (!in_array($u->status, self::FROM[$d['status']] ?? [], true)) {
            return 'ignored'; // пациент отменил или состояние уже дальше — старое сообщение игнорируется
        }
        $u->status = $d['status'];
        $failed = in_array($d['status'], [UploadStatus::REJECTED, UploadStatus::DUPLICATE, UploadStatus::FAILED], true);
        $u->reason = $failed ? ($d['reason'] ?? null) : null;
        $u->reason_code = $d['status'] === UploadStatus::REJECTED && ($d['code'] ?? null) !== null ? $d['code'] : null;
        $u->updated_at = time();
        $u->save(false);

        return 'applied';
    }
}
