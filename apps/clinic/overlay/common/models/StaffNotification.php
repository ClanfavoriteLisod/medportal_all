<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Уведомление сотруднику (мед.администратору или IT): одна строка на получателя. Текст не хранится готовым: в params лежат данные, а заголовок
 * и текст собирает StaffNotice на языке пользователя в момент показа (поэтому кабинет на украинском показывает и старые уведомления по-украински).
 *
 * @property int $id
 * @property int $user_id получатель
 * @property string $audience medadmin | it
 * @property string $kind вид (см. StaffNotice::KINDS)
 * @property string $severity info | success | warning | danger
 * @property string|null $params JSON
 * @property int|null $patient_id
 * @property string|null $study_iuid
 * @property string|null $dedupe_key
 * @property int $created_at
 * @property int|null $read_at
 * @property string|null $email_status queued | sent | failed; null — письмо не требовалось
 * @property int $email_attempts
 * @property string|null $email_error
 * @property int|null $email_sent_at
 * @property int $in_app 1 — видно на портале (колокольчик, список); 0 — запись только для письма
 */
class StaffNotification extends ActiveRecord
{
    /** В БД тексты ошибок и причин пишутся кодами (Tr::store), на язык интерфейса их переводит Tr::out при выводе. */
    public function beforeSave($insert)
    {
        \common\components\i18n\Tr::storeAttrs($this, ['email_error']);

        return parent::beforeSave($insert);
    }

    public const MEDADMIN = 'medadmin';
    public const IT = 'it';

    public static function tableName()
    {
        return '{{%staff_notification}}';
    }

    /** @return array<string,mixed> */
    public function paramsArray(): array
    {
        $a = $this->params === null || $this->params === '' ? [] : json_decode($this->params, true);

        return is_array($a) ? $a : [];
    }

    /** Сколько непрочитанных у пользователя. */
    public static function unreadCount(int $userId): int
    {
        return (int) static::inbox($userId)->andWhere(['read_at' => null])->count();
    }

    /** Уведомления, которые видны пользователю на портале (записи «только для письма» сюда не входят). */
    public static function inbox(int $userId): \yii\db\ActiveQuery
    {
        return static::find()->where(['user_id' => $userId, 'in_app' => 1]);
    }
}
