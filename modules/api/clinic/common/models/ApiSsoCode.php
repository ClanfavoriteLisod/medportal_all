<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Одноразовый код обмена на токены API после входа через домен: живёт минуту, в базе только SHA-256, привязан к сотруднику и к адресу SPA.
 *
 * @property int $id
 * @property string $code_hash
 * @property int $user_id
 * @property string $origin адрес SPA (схема://имя:порт), которому код выдан
 * @property int $created_at
 * @property int $expires_at
 * @property int|null $used_at
 */
class ApiSsoCode extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%api_sso_code}}';
    }
}
