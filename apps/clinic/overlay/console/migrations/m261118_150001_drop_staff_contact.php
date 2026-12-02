<?php

use yii\db\Migration;

/**
 * Удаляет устаревшую таблицу staff_contact: телефон администратора для пациентов давно хранится в mis_user.contact_phone.
 * Перед удалением номера, которых в карточке МИС ещё нет, переносятся (существующие значения не затираются). Повторно безопасна.
 */
class m261118_150001_drop_staff_contact extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%staff_contact}}', true) === null) {
            return;
        }
        $mis = $this->db->getTableSchema('{{%mis_user}}', true);
        if ($mis !== null && isset($mis->columns['contact_phone']) && $this->db->getTableSchema('{{%staff_branch_id}}', true) !== null) {
            $this->execute(
                'UPDATE {{%mis_user}} mu
                 JOIN {{%staff_branch_id}} sb ON sb.branch_id = mu.branch_id AND sb.mis_staff_id = mu.mis_id
                 JOIN {{%staff_contact}} sc ON sc.user_id = sb.user_id
                 SET mu.contact_phone = sc.phone
                 WHERE mu.contact_phone IS NULL OR mu.contact_phone = \'\''
            );
        }
        $this->dropTable('{{%staff_contact}}');
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%staff_contact}}', true) === null) {
            $this->createTable('{{%staff_contact}}', [
                'user_id' => $this->integer()->notNull(),
                'phone' => $this->string(20)->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'PRIMARY KEY(user_id)',
            ]);
        }
    }
}
