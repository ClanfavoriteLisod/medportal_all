<?php

use yii\db\Migration;

/**
 * Рабочие места (spec/MODULES.md, раздел 5): экземпляры кабинета сотрудников. Кто имеет доступ — право RBAC `workplace.<код>` у групп доступа
 * (отдельной таблицы групп нет: так доступ виден и в карточке группы). Разделы и вкладки — JSON-списки ключей из модулей; пусто — все.
 */
class m261203_200001_create_workplace extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%workplace}}', true) !== null) {
            return true;
        }
        $this->createTable('{{%workplace}}', [
            'id' => $this->primaryKey(),
            'code' => $this->string(32)->notNull()->unique(),
            'title' => $this->string(128)->notNull(),
            'enabled' => $this->boolean()->notNull()->defaultValue(true),
            'scope' => $this->string(8)->notNull()->defaultValue('own'),
            'sections' => $this->text()->null(),
            'blocks' => $this->text()->null(),
            'publish_policy' => $this->string(16)->notNull()->defaultValue('self'),
            'title_presets' => $this->text()->null(),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);

        return true;
    }

    public function safeDown()
    {
        $this->dropTable('{{%workplace}}');

        return true;
    }
}
