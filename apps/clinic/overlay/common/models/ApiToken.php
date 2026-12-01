<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Вход сотрудника через API кабинетов: токен доступа и refresh-токен (в базе только их SHA-256).
 *
 * @property int $id
 * @property int $user_id
 * @property string $access_hash
 * @property string $refresh_hash
 * @property string|null $key_hash SHA-256 от auth_key сотрудника на момент выдачи: сменился ключ — токен недействителен (NULL у токенов, выданных до появления колонки)
 * @property string $via password | sso
 * @property int $access_expires_at
 * @property int $refresh_expires_at
 * @property string|null $device название устройства или приложения (из запроса входа)
 * @property string|null $ip
 * @property int $created_at
 * @property int|null $last_used_at
 * @property int|null $revoked_at
 */
class ApiToken extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%api_token}}';
    }
}
