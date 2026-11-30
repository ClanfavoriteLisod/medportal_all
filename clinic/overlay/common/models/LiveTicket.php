<?php

namespace common\models;

use yii\db\ActiveRecord;

/**
 * Одноразовый билет подключения к хабу живых событий (SSE): живёт минуту, в базе только SHA-256, привязан к сотруднику, темам и адресу сайта.
 *
 * @property int $id
 * @property string $ticket_hash
 * @property int $user_id
 * @property string $topics темы через перевод строки
 * @property string|null $origin адрес сайта (схема://имя:порт), которому выдан; null — страница основного сайта
 * @property int $created_at
 * @property int $expires_at
 * @property int|null $used_at
 */
class LiveTicket extends ActiveRecord
{
    public static function tableName()
    {
        return '{{%live_ticket}}';
    }
}
