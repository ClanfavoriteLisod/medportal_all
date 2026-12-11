<?php

use yii\db\Migration;

/**
 * Видео процедур на портале (spec/MODULES.md, 7.5): запись о видео (файл и обложка — в хранилище клиники, здесь ключи объектов)
 * и документы под видео (UID документов; показываются только видимые пациенту по их собственной публикации).
 */
class m261204_100001_create_video_record extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%video_record}}', true) === null) {
            $this->createTable('{{%video_record}}', [
                'video_uid' => $this->string(32)->notNull(),
                'patient_id' => $this->integer()->notNull(),
                'title' => $this->string(255)->notNull(),
                'recorded_at' => $this->integer()->null(),
                'duration' => $this->integer()->null(),
                'width' => $this->integer()->null(),
                'height' => $this->integer()->null(),
                'size' => $this->bigInteger()->notNull()->defaultValue(0),
                'storage_key' => $this->string(255)->notNull(),
                'poster_key' => $this->string(255)->null(),
                'storage_code' => $this->string(32)->null(),
                'published' => $this->boolean()->notNull()->defaultValue(0),
                'expires_at' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'PRIMARY KEY(video_uid)',
            ]);
            $this->createIndex('ix-video_record-patient', '{{%video_record}}', ['patient_id', 'published']);
            $this->addForeignKey('fk-video_record-patient', '{{%video_record}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
        }
        if ($this->db->getTableSchema('{{%video_document}}', true) === null) {
            $this->createTable('{{%video_document}}', [
                'video_uid' => $this->string(32)->notNull(),
                'document_uid' => $this->string(32)->notNull(),
                'PRIMARY KEY(video_uid, document_uid)',
            ]);
            $this->createIndex('ix-video_document-document', '{{%video_document}}', 'document_uid');
            $this->addForeignKey('fk-video_document-video', '{{%video_document}}', 'video_uid', '{{%video_record}}', 'video_uid', 'CASCADE', 'CASCADE');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%video_document}}');
        $this->dropTable('{{%video_record}}');
    }
}
