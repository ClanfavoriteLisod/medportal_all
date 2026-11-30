<?php

use yii\db\Migration;

/**
 * Отправки пациента (исследования ZIP и документы): файл грузится браузером в хранилище «буфер», здесь — запись о нём и состояние.
 * Состояния ведёт клиника (забирает файл, проверяет, решает медадмин) и сообщает порталу через /clinicapi/uploads.
 */
class m261103_120001_create_patient_upload extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%patient_upload}}', true) !== null) {
            return;
        }
        $this->createTable('{{%patient_upload}}', [
            'id' => $this->primaryKey(),
            'upload_uid' => $this->string(32)->notNull(),
            'patient_id' => $this->integer()->notNull(),
            'kind' => $this->string(16)->notNull(),
            'status' => $this->string(16)->notNull(),
            'filename' => $this->string(255)->notNull(),
            'size' => $this->bigInteger()->notNull(),
            'content_type' => $this->string(64)->notNull(),
            'storage_key' => $this->string(255)->notNull(),
            'storage_code' => $this->string(32)->null(),
            'reason' => $this->string(300)->null(),
            'expires_at' => $this->integer()->notNull(),
            'uploaded_at' => $this->integer()->null(),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createIndex('ux-patient_upload-uid', '{{%patient_upload}}', 'upload_uid', true);
        $this->createIndex('ix-patient_upload-patient', '{{%patient_upload}}', ['patient_id', 'status', 'created_at']);
        $this->createIndex('ix-patient_upload-status', '{{%patient_upload}}', ['status', 'id']);
        $this->addForeignKey('fk-patient_upload-patient', '{{%patient_upload}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_upload}}');
    }
}
