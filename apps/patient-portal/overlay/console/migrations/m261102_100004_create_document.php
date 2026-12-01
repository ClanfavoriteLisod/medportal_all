<?php

use yii\db\Migration;

/**
 * Документы пациента на портале (ТЗ П-3, П-14): запись о документе (файл лежит в хранилище «данные», здесь — ключ объекта) и привязки к исследованиям
 * по Study UID (А-16). Привязка не требует, чтобы исследование уже было на портале: порядок команд от клиники значения не имеет.
 */
class m261102_100004_create_document extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%document}}', true) === null) {
            $this->createTable('{{%document}}', [
                'document_uid' => $this->string(32)->notNull(),
                'patient_id' => $this->integer()->notNull(),
                'doc_type' => $this->string(16)->notNull(),
                'doc_date' => $this->date()->notNull(),
                'comment' => $this->string(500)->null(),
                'filename' => $this->string(255)->notNull(),
                'mime' => $this->string(64)->notNull(),
                'size' => $this->bigInteger()->notNull(),
                'storage_key' => $this->string(255)->notNull(),
                'published' => $this->boolean()->notNull()->defaultValue(1),
                'expires_at' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'PRIMARY KEY(document_uid)',
            ]);
            $this->createIndex('ix-document-patient', '{{%document}}', ['patient_id', 'published']);
            $this->addForeignKey('fk-document-patient', '{{%document}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
        }
        if ($this->db->getTableSchema('{{%document_study}}', true) === null) {
            $this->createTable('{{%document_study}}', [
                'document_uid' => $this->string(32)->notNull(),
                'study_uid' => $this->string(64)->notNull(),
                'PRIMARY KEY(document_uid, study_uid)',
            ]);
            $this->createIndex('ix-document_study-study', '{{%document_study}}', 'study_uid');
            $this->addForeignKey('fk-document_study-document', '{{%document_study}}', 'document_uid', '{{%document}}', 'document_uid', 'CASCADE', 'CASCADE');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%document_study}}');
        $this->dropTable('{{%document}}');
    }
}
