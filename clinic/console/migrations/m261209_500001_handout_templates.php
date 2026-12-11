<?php

use yii\db\Migration;

/**
 * Конструктор документов пациенту (модуль «Печать и отправка»): изменённые в backend типы блоков, документы, оформление (строка `_theme`),
 * история версий и картинки. Встроенные типы блоков и документы лежат файлами в коде; строка в таблице — только когда их изменили
 * («Вернуть по умолчанию» удаляет строку). Повтор миграции безопасен.
 */
class m261209_500001_handout_templates extends Migration
{
    public function safeUp()
    {
        $opt = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;
        $long = $this->db->driverName === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
        if ($this->db->getTableSchema('{{%handout_block_type}}', true) === null) {
            $this->createTable('{{%handout_block_type}}', [
                'code' => $this->string(40)->notNull(),
                'body' => $long . ' NOT NULL',
                'updated_at' => $this->integer()->notNull(),
                'updated_by' => $this->integer()->null(),
                'PRIMARY KEY ([[code]])',
            ], $opt);
        }
        if ($this->db->getTableSchema('{{%handout_document}}', true) === null) {
            $this->createTable('{{%handout_document}}', [
                'code' => $this->string(40)->notNull(),
                'body' => $long . ' NOT NULL',
                'updated_at' => $this->integer()->notNull(),
                'updated_by' => $this->integer()->null(),
                'PRIMARY KEY ([[code]])',
            ], $opt);
        }
        if ($this->db->getTableSchema('{{%handout_version}}', true) === null) {
            $this->createTable('{{%handout_version}}', [
                'id' => $this->primaryKey(),
                'kind' => $this->string(16)->notNull(),
                'code' => $this->string(40)->notNull(),
                'body' => $long . ' NULL',
                'note' => $this->string(255)->null(),
                'created_at' => $this->integer()->notNull(),
                'created_by' => $this->integer()->null(),
            ], $opt);
            $this->createIndex('idx_handout_version_code', '{{%handout_version}}', ['kind', 'code', 'id']);
        }
        if ($this->db->getTableSchema('{{%handout_asset}}', true) === null) {
            $this->createTable('{{%handout_asset}}', [
                'id' => $this->primaryKey(),
                'name' => $this->string(255)->notNull(),
                'mime' => $this->string(64)->notNull(),
                'data' => ($this->db->driverName === 'mysql' ? 'MEDIUMBLOB' : 'BLOB') . ' NOT NULL',
                'created_at' => $this->integer()->notNull(),
                'created_by' => $this->integer()->null(),
            ], $opt);
        }
    }

    public function safeDown()
    {
        foreach (['handout_asset', 'handout_version', 'handout_document', 'handout_block_type'] as $t) {
            if ($this->db->getTableSchema('{{%' . $t . '}}', true) !== null) {
                $this->dropTable('{{%' . $t . '}}');
            }
        }
    }
}
