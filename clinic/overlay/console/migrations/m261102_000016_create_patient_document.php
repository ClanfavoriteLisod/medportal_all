<?php

use yii\db\Migration;

/**
 * Документы пациента (ТЗ А-4, А-7…А-9, А-16): сам документ (текущая версия), история версий файла и привязки документа к исследованиям (по Study UID;
 * в PACS ничего не пишется). Оригиналы файлов хранятся на сервере клиники (runtime/documents, все версии), облачная копия текущей версии — в хранилище «данные» (для портала, на срок хранения).
 */
class m261102_000016_create_patient_document extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%patient_document}}', true) === null) {
            $this->createTable('{{%patient_document}}', [
                'id' => $this->primaryKey(),
                'uid' => $this->string(32)->notNull(), // непредсказуемый публичный идентификатор (в адресах и на портале)
                'patient_id' => $this->integer()->notNull(),
                'doc_type' => $this->string(16)->notNull(), // discharge | prescription | conclusion | other
                'doc_date' => $this->date()->notNull(),
                'comment' => $this->string(500)->null(),
                'filename' => $this->string(255)->notNull(), // имя файла, под которым его увидит пациент
                'mime' => $this->string(64)->notNull(),
                'size' => $this->bigInteger()->notNull(),
                'sha256' => $this->string(64)->null(),
                'storage_key' => $this->string(255)->null(), // копия текущей версии в хранилище «данные»; null — в облако ещё не выгружена
                'cloud_version' => $this->integer()->null(), // версия файла, копия которой лежит в облаке (отстаёт от version после замены, пока новая не выгружена)
                'cloud_uploaded_at' => $this->integer()->null(),
                'version' => $this->integer()->notNull()->defaultValue(1),
                'published' => $this->boolean()->notNull()->defaultValue(1), // 0 — скрыт от пациента
                'uploaded_at' => $this->integer()->notNull(),
                'expires_at' => $this->integer()->null(), // конец срока хранения облачной копии
                'created_by' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
                'deleted_at' => $this->integer()->null(), // мягкое удаление (А-9)
                'deleted_by' => $this->integer()->null(),
                'files_purged_at' => $this->integer()->null(), // файлы удалённого документа убраны из хранилища
            ]);
            $this->createIndex('ux-patient_document-uid', '{{%patient_document}}', 'uid', true);
            $this->createIndex('ix-patient_document-patient', '{{%patient_document}}', ['patient_id', 'deleted_at']);
        }
        if ($this->db->getTableSchema('{{%patient_document_version}}', true) === null) {
            $this->createTable('{{%patient_document_version}}', [
                'id' => $this->primaryKey(),
                'document_id' => $this->integer()->notNull(),
                'version' => $this->integer()->notNull(),
                'filename' => $this->string(255)->notNull(),
                'mime' => $this->string(64)->notNull(),
                'size' => $this->bigInteger()->notNull(),
                'sha256' => $this->string(64)->null(),
                'uploaded_by' => $this->integer()->null(),
                'uploaded_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux-patient_document_version', '{{%patient_document_version}}', ['document_id', 'version'], true);
        }
        if ($this->db->getTableSchema('{{%patient_document_study}}', true) === null) {
            $this->createTable('{{%patient_document_study}}', [
                'document_id' => $this->integer()->notNull(),
                'study_iuid' => $this->string(64)->notNull(),
                'attached_by' => $this->integer()->null(),
                'attached_at' => $this->integer()->notNull(),
                'PRIMARY KEY(document_id, study_iuid)',
            ]);
            $this->createIndex('ix-patient_document_study-study', '{{%patient_document_study}}', 'study_iuid');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_document_study}}');
        $this->dropTable('{{%patient_document_version}}');
        $this->dropTable('{{%patient_document}}');
    }
}
