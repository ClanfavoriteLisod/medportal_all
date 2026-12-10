<?php

use yii\db\Migration;

/** Модуль основы «Меню»: правки бокового меню backend и frontend поверх файлов (JSON на меню). */
class m261207_200001_create_menu_config extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%menu_config}}', true) !== null) {
            return;
        }
        $this->createTable('{{%menu_config}}', [
            'menu' => $this->string(16)->notNull(),
            'data' => 'LONGTEXT NOT NULL',
            'updated_at' => $this->integer()->notNull(),
            'updated_by' => $this->integer()->null(),
        ]);
        $this->addPrimaryKey('pk_menu_config', '{{%menu_config}}', 'menu');
    }

    public function safeDown()
    {
        $this->dropTable('{{%menu_config}}');
    }
}
