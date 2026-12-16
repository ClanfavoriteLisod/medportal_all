<?php

use yii\db\Migration;

/**
 * Постоянный журнал объединения персон и уникальные блокировки patient.id.
 * Таблицы находятся только в БД Clinic; Portal ведёт собственный inbox.
 */
class m261216_900001_patient_merge_operation extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%patient_merge_operation}}', true) === null) {
            $this->createTable('{{%patient_merge_operation}}', [
                'operation_id' => $this->string(64)->notNull(),
                'source_patient_id' => $this->integer()->notNull(),
                'target_patient_id' => $this->integer()->notNull(),
                'current_primary_moid' => $this->string(64)->notNull(),
                'status' => $this->string(24)->notNull(),
                'retry_from_status' => $this->string(24)->null(),
                'error_code' => $this->string(64)->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'portal_prepared_at' => $this->integer()->null(),
                'clinic_applied_at' => $this->integer()->null(),
                'portal_applied_at' => $this->integer()->null(),
                'completed_at' => $this->integer()->null(),
                'rejected_at' => $this->integer()->null(),
                'PRIMARY KEY(operation_id)',
            ]);
            $this->createIndex('ix-patient_merge_operation-status', '{{%patient_merge_operation}}', ['status', 'updated_at']);
            $this->createIndex('ix-patient_merge_operation-source', '{{%patient_merge_operation}}', 'source_patient_id');
            $this->createIndex('ix-patient_merge_operation-target', '{{%patient_merge_operation}}', 'target_patient_id');
        }

        if ($this->db->getTableSchema('{{%patient_merge_lock}}', true) === null) {
            $this->createTable('{{%patient_merge_lock}}', [
                'patient_id' => $this->integer()->notNull(),
                'operation_id' => $this->string(64)->notNull(),
                'created_at' => $this->integer()->notNull(),
                'PRIMARY KEY(patient_id)',
            ]);
            $this->createIndex('ix-patient_merge_lock-operation', '{{%patient_merge_lock}}', 'operation_id');
            $this->addForeignKey(
                'fk-patient_merge_lock-operation',
                '{{%patient_merge_lock}}',
                'operation_id',
                '{{%patient_merge_operation}}',
                'operation_id',
                'CASCADE',
                'CASCADE'
            );
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_merge_lock}}');
        $this->dropTable('{{%patient_merge_operation}}');
    }
}
