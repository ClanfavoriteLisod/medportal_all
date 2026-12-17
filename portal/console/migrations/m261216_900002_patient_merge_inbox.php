<?php

use yii\db\Migration;

/**
 * Inbox и durable locks для PREPARE/COMMIT объединения персон на Portal.
 * Блокировки удерживаются от PREPARE до COMMIT/REJECT; кабинеты временно переводятся в blocked.
 */
class m261216_900002_patient_merge_inbox extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%patient_merge_inbox}}', true) === null) {
            $this->createTable('{{%patient_merge_inbox}}', [
                'operation_id' => $this->char(32)->notNull(),
                'source_patient_id' => $this->integer()->notNull(),
                'target_patient_id' => $this->integer()->notNull(),
                'current_primary_moid' => $this->string(64)->notNull(),
                'status' => $this->string(16)->notNull(), // preparing | prepared | rejected | applied
                'error_code' => $this->string(64)->null(),
                'source_cabinet_status' => $this->string(8)->null(),
                'target_cabinet_status' => $this->string(8)->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'applied_at' => $this->integer()->null(),
                'PRIMARY KEY(operation_id)',
            ]);
            $this->createIndex('ix-patient_merge_inbox-status', '{{%patient_merge_inbox}}', ['status', 'updated_at']);
        }

        if ($this->db->getTableSchema('{{%patient_merge_lock}}', true) === null) {
            $this->createTable('{{%patient_merge_lock}}', [
                'patient_id' => $this->integer()->notNull(),
                'operation_id' => $this->char(32)->notNull(),
                'created_at' => $this->integer()->notNull(),
                'PRIMARY KEY(patient_id)',
            ]);
            $this->createIndex('ix-patient_merge_lock-operation', '{{%patient_merge_lock}}', 'operation_id');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_merge_lock}}');
        $this->dropTable('{{%patient_merge_inbox}}');
    }
}
