<?php

use yii\db\Migration;

/**
 * Документы в выгрузке для рентгенолога (spec/DOCUMENTS.md, раздел 5а): что положить в папку «Документы» архива —
 * документ из карточки (`document_id`) или свой файл только для этой выгрузки (`path` — в папке задачи, удаляется вместе с ней).
 */
class m261215_400001_study_export_document extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%study_export_document}}', true) !== null) {
            return;
        }
        $opts = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $this->createTable('{{%study_export_document}}', [
            'id' => $this->primaryKey(),
            'export_id' => $this->integer()->notNull(),
            'document_id' => $this->integer()->null()->comment('документ из карточки; пусто — свой файл выгрузки'),
            'name' => $this->string(255)->notNull()->comment('имя файла в архиве'),
            'path' => $this->string(500)->null()->comment('свой файл: путь в папке задачи'),
            'size' => $this->bigInteger()->null(),
        ], $opts);
        $this->createIndex('ix-study_export_document-export', '{{%study_export_document}}', 'export_id');
        $this->createIndex('ix-study_export_document-document', '{{%study_export_document}}', 'document_id');
        $this->addForeignKey('fk-study_export_document-export', '{{%study_export_document}}', 'export_id', '{{%study_export}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown()
    {
        $this->dropTable('{{%study_export_document}}');
    }
}
