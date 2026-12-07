<?php

use yii\db\Migration;

/**
 * Документы из МИС: шапки и подвалы, загруженные из Doctor Eleks (dbo.DocumentHeader / dbo.DocumentFooter) — HTML с картинками внутри,
 * и выбор, какие подставлять: по умолчанию для подразделения и по шаблону документа (template_id).
 */
class m261207_500001_mis_doc_parts extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%mis_doc_part}}', true) === null) {
            $this->createTable('{{%mis_doc_part}}', [
                'id' => $this->primaryKey(),
                'branch_id' => $this->integer()->notNull(),
                'kind' => $this->string(8)->notNull(),
                'mis_id' => $this->integer()->notNull(),
                'name' => $this->string(255)->notNull()->defaultValue(''),
                'html' => 'LONGTEXT NULL',
                'mis_dlc' => $this->string(32)->null(),
                'synced_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux_mis_doc_part', '{{%mis_doc_part}}', ['branch_id', 'kind', 'mis_id'], true);
        }
        if ($this->db->getTableSchema('{{%mis_doc_layout}}', true) === null) {
            $this->createTable('{{%mis_doc_layout}}', [
                'id' => $this->primaryKey(),
                'branch_id' => $this->integer()->notNull(),
                'template_id' => $this->integer()->notNull()->defaultValue(0), // 0 — по умолчанию для подразделения, иначе dbo.DocumentTemplate
                'template_name' => $this->string(255)->notNull()->defaultValue(''),
                'header_id' => $this->integer()->null(), // mis_id шапки; 0 — без; null — у шаблона «как по умолчанию»
                'footer_id' => $this->integer()->null(),
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux_mis_doc_layout', '{{%mis_doc_layout}}', ['branch_id', 'template_id'], true);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%mis_doc_layout}}');
        $this->dropTable('{{%mis_doc_part}}');
    }
}
