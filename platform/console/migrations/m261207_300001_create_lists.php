<?php

use yii\db\Migration;

/**
 * Модуль основы «Списки»: списки (код, название, вид элементов), элементы (ссылка на объект или строка с переводами, порядок)
 * и привязки «слот модуля + область (пусто — по умолчанию, workplace:<id> — рабочее место) → список».
 */
class m261207_300001_create_lists extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%list_def}}', true) !== null) {
            return;
        }
        $this->createTable('{{%list_def}}', [
            'id' => $this->primaryKey(),
            'code' => $this->string(64)->notNull()->unique(),
            'title' => $this->string(128)->notNull(),
            'kind' => $this->string(64)->notNull(),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
        $this->createTable('{{%list_item}}', [
            'id' => $this->primaryKey(),
            'list_id' => $this->integer()->notNull(),
            'ref_id' => $this->integer()->null(),
            'text' => $this->text()->null(),
            'sort' => $this->integer()->notNull()->defaultValue(0),
        ]);
        $this->createIndex('idx_list_item_list', '{{%list_item}}', ['list_id', 'sort']);
        $this->addForeignKey('fk_list_item_list', '{{%list_item}}', 'list_id', '{{%list_def}}', 'id', 'CASCADE', 'CASCADE');
        $this->createTable('{{%list_binding}}', [
            'id' => $this->primaryKey(),
            'slot' => $this->string(64)->notNull(),
            'scope' => $this->string(64)->notNull()->defaultValue(''),
            'list_id' => $this->integer()->notNull(),
        ]);
        $this->createIndex('ux_list_binding', '{{%list_binding}}', ['slot', 'scope'], true);
        $this->addForeignKey('fk_list_binding_list', '{{%list_binding}}', 'list_id', '{{%list_def}}', 'id', 'RESTRICT', 'CASCADE');
    }

    public function safeDown()
    {
        $this->dropTable('{{%list_binding}}');
        $this->dropTable('{{%list_item}}');
        $this->dropTable('{{%list_def}}');
    }
}
