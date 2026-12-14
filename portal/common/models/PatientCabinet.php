<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Кабинет пациента на портале: доступ (телефон-логин, хеш пароля, хеш ссылки) отдельно от профиля пациента. Заводит и меняет клиника
 * (команды cabinet.upsert, patient.credentials, patient.access_link); пациент сам меняет пароль и ссылку.
 *
 * @property int $id
 * @property int $patient_id
 * @property string|null $phone необязательный; если есть — логин при входе по паролю (не уникален: семья)
 * @property string $status active | blocked
 * @property string|null $password_hash хеш пароля (его присылает клиника, сам пароль на портал не передаётся)
 * @property int $must_change_password сменить временный пароль при первом входе
 * @property int|null $password_changed_at
 * @property string|null $link_key_hash SHA-256 ключа входа по ссылке (сам ключ не хранится)
 * @property int|null $link_issued_at
 * @property int|null $link_last_used_at
 * @property int $access_epoch растёт при замене/отзыве ссылки: сеансы по прежней ссылке закрываются
 * @property int|null $last_login_at
 * @property int $created_at
 * @property int $updated_at
 *
 * @property-read Patient $patient
 */
class PatientCabinet extends ActiveRecord
{
    public const ACTIVE = 'active';
    public const BLOCKED = 'blocked';

    public static function tableName()
    {
        return '{{%patient_cabinet}}';
    }

    /** Пациент должен сменить выданный пароль, прежде чем пользоваться кабинетом: признак от клиники и настройка auth.force_password_change. */
    public function mustChangePassword(): bool
    {
        return (int) $this->must_change_password === 1 && (bool) \Yii::$app->settings->get('auth.force_password_change');
    }

    public function getPatient()
    {
        return $this->hasOne(Patient::class, ['id' => 'patient_id']);
    }

    public function isActive(): bool
    {
        return $this->status === self::ACTIVE;
    }
}
