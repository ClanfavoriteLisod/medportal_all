<?php

use yii\db\Migration;

/**
 * Карточки пациента в МИС подразделений (аналог patients_relation прежней системы): у одного человека
 * может быть карточка в главной клинике и в филиале. По (branch_id, mis_pt_id) карточка обновляется при импорте.
 */
class m261031_000002_create_patient_mis_card_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%patient_mis_card}}', [
            'id' => $this->primaryKey(),
            'patient_id' => $this->integer()->notNull(),
            'branch_id' => $this->integer()->notNull(),
            'mis_pt_id' => $this->string(64)->notNull(), // внутренний ключ карточки в МИС (PatientID / pt_id)
            'mis_moid' => $this->string(64)->notNull(), // ИД пациента в этой МИС
            'linked_moid' => $this->string(64)->null(), // ИД той же персоны в другой клинике
            'alive' => $this->boolean()->notNull()->defaultValue(1),
            'is_test' => $this->boolean()->notNull()->defaultValue(0),
            'profit' => $this->boolean()->null(),
            'operator_id' => $this->string(64)->null(),
            'created_mis_at' => $this->integer()->null(),
            'dlc' => $this->string(32)->notNull(), // дата последнего изменения в МИС (Y-m-d H:i:s.fff)
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('ux-patient_mis_card-branch_ptid', '{{%patient_mis_card}}', ['branch_id', 'mis_pt_id'], true);
        $this->createIndex('ix-patient_mis_card-patient', '{{%patient_mis_card}}', 'patient_id');
        $this->createIndex('ix-patient_mis_card-branch_moid', '{{%patient_mis_card}}', ['branch_id', 'mis_moid']);
        $this->addForeignKey('fk-patient_mis_card-patient', '{{%patient_mis_card}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-patient_mis_card-branch', '{{%patient_mis_card}}', 'branch_id', '{{%branch}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_mis_card}}');
    }
}
