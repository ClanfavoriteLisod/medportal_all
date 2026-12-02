<?php

use yii\db\Migration;

/** Удержание выгрузки убрано: настройки consent.hold_export и guest.enabled удаляются из базы. Повторно безопасна. */
class m261119_090001_drop_hold_settings extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            $this->delete('{{%setting}}', ['name' => ['consent.hold_export', 'guest.enabled', 'guest.days']]);
        }
    }

    public function safeDown()
    {
    }
}
