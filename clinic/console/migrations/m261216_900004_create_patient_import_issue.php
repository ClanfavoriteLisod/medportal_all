<?php

use yii\\db\\Migration;

/**
 * Устойчивый реестр карточек МИС, которые нельзя безопасно обработать автоматически.
 *
 * Одна строка на карточку-источник. Payload хранит снимок PatientRecord,
 * чтобы курсор импорта мог продвигаться без потери проблемной записи.
 */
class m261216_900004_create_patient_import_issue extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%patient_import_issue}}', true) !== null) {
            return;
        }

        $this->createTable('{{%patient_import_issue}}', [
            'id' => $this->primaryKey(),
            'branch_id' => $this->integer()->notNull(),
            'mis_pt_id' => $this->string(64)->notNull(),
            'patient_id' => $this->integer()->null(),
            'conflicting_patient_id' => $this->integer()->null(),
            'merge_operation_id' => $this->string(64)->null(),
            'issue_type' => $this->string(32)->notNull(),
            'status' => $this->string(24)->notNull()->defaultValue('pending'),
            'source_dlc' => $this->string(32)->notNull(),
            'payload' => $this->text()->notNull(),
            'error_message' => $this->text()->null(),
            'attempts' => $this->integer()->notNull()->defaultValue(0),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
            'resolved_at' => $this->integer()->null(),
        ]);

        $this->createIndex(
            'ux-patient_import_issue-source',
            '{{%patient_import_issue}}',
            ['branch_id', 'mis_pt_id'],
            true
        );
        $this->createIndex(
            'ix-patient_import_issue-status',
            '{{%patient_import_issue}}',
            ['status', 'updated_at']
        );
        $this->createIndex(
            'ix-patient_import_issue-operation',
            '{{%patient_import_issue}}',
            'merge_operation_id'
        );
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_import_issue}}');
    }
}
