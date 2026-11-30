<?php

namespace common\models;

use common\components\security\SecretBox;
use yii\db\ActiveRecord;

/**
 * Исследование пациента на портале (передано клиникой).
 *
 * @property string $study_uid
 * @property int $patient_id
 * @property string $status preparing | ready | revoked | expired
 * @property string|null $modality
 * @property string|null $study_date
 * @property string|null $description
 * @property string|null $archive_name
 * @property string|null $archive_key
 * @property string|null $archive_storage код профиля хранилища, где лежит архив (пусто — по умолчанию)
 * @property int|null $archive_size
 * @property string|null $password зашифрован (SecretBox)
 * @property int|null $expires_at
 * @property int $can_rebuild истёк, и клиника разрешила пациенту запросить подготовку заново
 * @property int|null $rebuild_requested_at когда пациент запросил подготовку заново (пока клиника не ответила — исследование «готується»)
 */
class Study extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%study}}';
    }

    public function getPatient()
    {
        return $this->hasOne(Patient::class, ['id' => 'patient_id']);
    }

    /** Пароль архива для показа пациенту; null — нет. */
    public function plainPassword(): ?string
    {
        return SecretBox::decrypt($this->password);
    }
}
