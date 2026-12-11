<?php

use yii\db\Migration;

/**
 * Записи видео процедур (spec/MODULES.md, 7.2): файл из общей папки, привязанный к пациенту вручную («Додати відео»), и его путь
 * копия → подготовка → облако → публикация. `video_document` — документы пациента, прикреплённые к видео (как patient_document_study).
 */
class m261203_500001_create_video_record extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%video_record}}', true) === null) {
            $this->createTable('{{%video_record}}', [
                'id' => $this->primaryKey(),
                'uid' => $this->string(32)->notNull()->unique(),
                'patient_id' => $this->integer()->notNull(),
                'workplace_id' => $this->integer()->null(),
                'source_id' => $this->integer()->null(),
                'source_path' => $this->string(1024)->notNull(),
                'size' => $this->bigInteger()->notNull()->defaultValue(0),
                'fingerprint' => $this->string(80)->notNull(),
                'recorded_at' => $this->integer()->null(),
                'title' => $this->string(255)->notNull(),
                'doctor_id' => $this->integer()->null(),
                'comment' => $this->text()->null(),
                'mute' => $this->boolean()->notNull()->defaultValue(false),
                'status' => $this->string(16)->notNull()->defaultValue('queued'),
                'local_path' => $this->string(1024)->null(),
                'storage_code' => $this->string(64)->null(),
                'storage_key' => $this->string(512)->null(),
                'poster_key' => $this->string(512)->null(),
                'duration' => $this->integer()->null(),
                'width' => $this->integer()->null(),
                'height' => $this->integer()->null(),
                'published_by' => $this->integer()->null(),
                'published_at' => $this->integer()->null(),
                'expires_at' => $this->integer()->null(),
                'error' => $this->text()->null(),
                'created_by' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'deleted_at' => $this->integer()->null(),
                'deleted_by' => $this->integer()->null(),
            ]);
            $this->createIndex('ix-video_record-patient', '{{%video_record}}', ['patient_id', 'recorded_at']);
            $this->createIndex('ix-video_record-workplace', '{{%video_record}}', ['workplace_id', 'created_at']);
            $this->createIndex('ix-video_record-status', '{{%video_record}}', ['status']);
            $this->createIndex('ix-video_record-fingerprint', '{{%video_record}}', ['fingerprint']);
            $this->createIndex('ix-video_record-source', '{{%video_record}}', ['source_id', 'created_by']);
            $this->addForeignKey('fk_video_record_patient', '{{%video_record}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey('fk_video_record_workplace', '{{%video_record}}', 'workplace_id', '{{%workplace}}', 'id', 'SET NULL', 'CASCADE');
            $this->addForeignKey('fk_video_record_source', '{{%video_record}}', 'source_id', '{{%video_source}}', 'id', 'SET NULL', 'CASCADE');
        }
        if ($this->db->getTableSchema('{{%video_document}}', true) === null) {
            $this->createTable('{{%video_document}}', [
                'video_id' => $this->integer()->notNull(),
                'document_id' => $this->integer()->notNull(),
                'attached_by' => $this->integer()->null(),
                'attached_at' => $this->integer()->notNull(),
                'PRIMARY KEY (video_id, document_id)',
            ]);
            $this->addForeignKey('fk_video_document_video', '{{%video_document}}', 'video_id', '{{%video_record}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey('fk_video_document_document', '{{%video_document}}', 'document_id', '{{%patient_document}}', 'id', 'CASCADE', 'CASCADE');
        }

        return true;
    }

    public function safeDown()
    {
        $this->dropTable('{{%video_document}}');
        $this->dropTable('{{%video_record}}');

        return true;
    }
}
