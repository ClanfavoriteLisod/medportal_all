<?php

use yii\db\Migration;

/**
 * Отправки пациентов в клинике (исследования ZIP и документы): записи, которые воркер upload-intake забирает с портала, проверяет и отдаёт на решение
 * медадмину. Файл лежит в хранилище «буфер» (storage_code); result_key — документ после приведения к PDF. patient_upload_study — UID исследований из архива
 * (поиск дублей среди присланного ранее).
 */
class m261103_130001_create_patient_upload extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%patient_upload}}', true) === null) {
            $this->createTable('{{%patient_upload}}', [
                'id' => $this->primaryKey(),
                'upload_uid' => $this->string(32)->notNull(),
                'patient_id' => $this->integer()->notNull(),
                'moid' => $this->string(64)->null(),
                'kind' => $this->string(16)->notNull(),
                'filename' => $this->string(255)->notNull(),
                'size' => $this->bigInteger()->notNull(),
                'storage_key' => $this->string(255)->notNull(),
                'storage_code' => $this->string(32)->null(),
                'result_key' => $this->string(255)->null(),
                'result_size' => $this->bigInteger()->null(),
                'status' => $this->string(16)->notNull(),
                'sha256' => $this->string(64)->null(),
                'report' => $this->text()->null(),
                'reason' => $this->string(500)->null(),
                'patient_reason' => $this->string(300)->null(),
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'error' => $this->text()->null(),
                'result_sent' => $this->boolean()->notNull()->defaultValue(0),
                'decided_by' => $this->integer()->null(),
                'decided_at' => $this->integer()->null(),
                'uploaded_at' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux-patient_upload-uid', '{{%patient_upload}}', 'upload_uid', true);
            $this->createIndex('ix-patient_upload-status', '{{%patient_upload}}', ['status', 'id']);
            $this->createIndex('ix-patient_upload-sha', '{{%patient_upload}}', 'sha256');
            $this->createIndex('ix-patient_upload-sent', '{{%patient_upload}}', ['result_sent', 'status']);
            $this->createIndex('ix-patient_upload-patient', '{{%patient_upload}}', 'patient_id');
        }
        if ($this->db->getTableSchema('{{%patient_upload_study}}', true) === null) {
            $this->createTable('{{%patient_upload_study}}', [
                'upload_id' => $this->integer()->notNull(),
                'study_uid' => $this->string(64)->notNull(),
                'PRIMARY KEY(upload_id, study_uid)',
            ]);
            $this->createIndex('ix-patient_upload_study-uid', '{{%patient_upload_study}}', 'study_uid');
            $this->addForeignKey('fk-patient_upload_study-upload', '{{%patient_upload_study}}', 'upload_id', '{{%patient_upload}}', 'id', 'CASCADE', 'CASCADE');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_upload_study}}');
        $this->dropTable('{{%patient_upload}}');
    }
}
