<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Пациент на портале (данные, переданные клиникой). Доступ к кабинету — в PatientCabinet (отдельная таблица).
 *
 * @property int $id ИД пациента в клинике
 * @property string $moid
 * @property string $full_name
 * @property string|null $dob
 * @property string|null $admin_name ответственный администратор (имя)
 * @property string|null $admin_phone его телефон для связи
 * @property int $sms_enabled SMS-уведомления (по умолчанию выключены; включает администратор клиники или сам пациент)
 * @property int $email_enabled email-уведомления (так же)
 * @property string|null $notify_phone номер для SMS-уведомлений (+380…; не логин)
 * @property string|null $notify_email адрес для писем-уведомлений
 * @property string|null $language язык пациента (uk-UA, ru-RU, en-US; пусто — украинский)
 * @property int $created_at
 * @property int $updated_at
 */
class Patient extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient}}';
    }

    /** Кабинет (доступ): телефон, хеши пароля и ссылки. Нет кабинета — войти нельзя. */
    public function getCabinet()
    {
        return $this->hasOne(PatientCabinet::class, ['patient_id' => 'id']);
    }

    public function getStudies()
    {
        return $this->hasMany(Study::class, ['patient_id' => 'id']);
    }
}
