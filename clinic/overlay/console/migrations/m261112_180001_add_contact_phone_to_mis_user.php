<?php

use yii\db\Migration;

/**
 * Телефон администратора для пациентов переезжает с «личного номера сотрудника» (staff_contact) на карточку пользователя МИС:
 * mis_user.contact_phone. Ранее внесённые номера переносятся через сопоставление staff_branch_id; таблица staff_contact остаётся нетронутой.
 * Повторно безопасна: существующие значения не затираются.
 */
class m261112_180001_add_contact_phone_to_mis_user extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%mis_user}}', true);
        if ($table === null) {
            return;
        }
        if (!isset($table->columns['contact_phone'])) {
            $this->addColumn('{{%mis_user}}', 'contact_phone', $this->string(20)->null());
        }
        if ($this->db->getTableSchema('{{%staff_contact}}', true) !== null && $this->db->getTableSchema('{{%staff_branch_id}}', true) !== null) {
            $this->execute(
                'UPDATE {{%mis_user}} mu
                 JOIN {{%staff_branch_id}} sb ON sb.branch_id = mu.branch_id AND sb.mis_staff_id = mu.mis_id
                 JOIN {{%staff_contact}} sc ON sc.user_id = sb.user_id
                 SET mu.contact_phone = sc.phone
                 WHERE mu.contact_phone IS NULL OR mu.contact_phone = \'\''
            );
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%mis_user}}', true);
        if ($table !== null && isset($table->columns['contact_phone'])) {
            $this->dropColumn('{{%mis_user}}', 'contact_phone');
        }
    }
}
