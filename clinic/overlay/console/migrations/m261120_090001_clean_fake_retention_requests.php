<?php

use yii\db\Migration;

/**
 * Раньше любое событие портала, которое клиника не знала (например, «вход разблокирован»), записывалось как заявка пациента «Підготувати образ»:
 * у такой «заявки» вместо UID исследования случайный ключ события (32 символа без точек). Настоящие UID исследований содержат точки.
 */
class m261120_090001_clean_fake_retention_requests extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%retention_request}}', true) !== null) {
            $this->delete('{{%retention_request}}', ['not like', 'study_uid', '.']);
        }
    }

    public function safeDown()
    {
        return true;
    }
}
