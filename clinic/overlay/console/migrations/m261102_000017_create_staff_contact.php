<?php

use yii\db\Migration;

/** Телефон сотрудника для связи с пациентами (мед.администратор вносит сам): показывается пациенту в кабинете как «номер вашего администратора». */
class m261102_000017_create_staff_contact extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%staff_contact}}', true) === null) {
            $this->createTable('{{%staff_contact}}', [
                'user_id' => $this->integer()->notNull(),
                'phone' => $this->string(20)->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'PRIMARY KEY(user_id)',
            ]);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%staff_contact}}');
    }
}
