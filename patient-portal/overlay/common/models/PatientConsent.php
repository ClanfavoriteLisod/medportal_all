<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Согласие пациента данной версии (одним действием принимаются оба: cookies и использование портала с передачей данных в хранилище ЕС/США).
 *
 * @property int $id
 * @property int $patient_id
 * @property string $version_hash md5 версии согласий (настройка consent.version)
 * @property int $cookies_at
 * @property int $terms_at
 * @property string|null $ip
 * @property string|null $user_agent
 */
class PatientConsent extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%patient_consent}}';
    }
}
