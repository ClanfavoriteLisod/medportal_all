<?php

use yii\db\Migration;

/** Ответственный администратор пациента (имя и телефон для связи): показывается в кабинете, передаётся клиникой вместе с данными пациента. */
class m261102_100005_add_admin_to_patient extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t !== null && !isset($t->columns['admin_name'])) {
            $this->addColumn('{{%patient}}', 'admin_name', $this->string(255)->null());
        }
        if ($t !== null && !isset($t->columns['admin_phone'])) {
            $this->addColumn('{{%patient}}', 'admin_phone', $this->string(20)->null());
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient}}', 'admin_phone');
        $this->dropColumn('{{%patient}}', 'admin_name');
    }
}
