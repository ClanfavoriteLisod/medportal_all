<?php

use yii\db\Migration;

/**
 * Ответственный администратор — свойство карточки пациента в МИС подразделения (admin_staff_id: его идентификатор в МИС
 * этого же подразделения). Учётная запись системы определяется на лету через staff_branch_id, поэтому исправление
 * сопоставления сотрудника сразу меняет «чьи» пациенты, без повторного импорта. Пациент с карточками в нескольких
 * подразделениях виден администраторам всех этих подразделений.
 * Значение переносится из patient.mis_admin_* (для карточки того подразделения, откуда оно взято); остальные карточки
 * заполнятся при следующем чтении пациента из МИС (полная сверка: php yii mis/import <подразделение> --full).
 * Повторно безопасна.
 */
class m261111_150007_add_admin_to_patient_mis_card extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        if ($table === null) {
            return;
        }
        if (!isset($table->columns['admin_staff_id'])) {
            $this->addColumn('{{%patient_mis_card}}', 'admin_staff_id', $this->string(64)->null()->after('operator_id'));
        }
        $indexes = $this->db->getSchema()->getTableIndexes('{{%patient_mis_card}}', true);
        $has = false;
        foreach ($indexes as $i) {
            $has = $has || $i->name === 'ix-patient_mis_card-branch_admin';
        }
        if (!$has) {
            $this->createIndex('ix-patient_mis_card-branch_admin', '{{%patient_mis_card}}', ['branch_id', 'admin_staff_id']);
        }
        $this->execute(
            'UPDATE {{%patient_mis_card}} c JOIN {{%patient}} p ON p.id = c.patient_id '
            . 'SET c.admin_staff_id = p.mis_admin_staff_id '
            . 'WHERE c.admin_staff_id IS NULL AND p.mis_admin_staff_id IS NOT NULL AND c.branch_id = p.mis_admin_branch_id'
        );
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        if ($table !== null && isset($table->columns['admin_staff_id'])) {
            $this->dropIndex('ix-patient_mis_card-branch_admin', '{{%patient_mis_card}}');
            $this->dropColumn('{{%patient_mis_card}}', 'admin_staff_id');
        }
    }
}
