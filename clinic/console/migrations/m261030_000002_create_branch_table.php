<?php

use yii\db\Migration;

/**
 * Справочник подразделений (А-21): главная клиника и любое число филиалов. Подразделения не зашиты в код и не создаются
 * миграцией: их добавляют в backend (Система → Подразделения) вместе с приставкой ИД и подключением к МИС.
 */
class m261030_000002_create_branch_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%branch}}', [
            'id' => $this->primaryKey(),
            'name' => $this->string(128)->notNull(),
            'is_main' => $this->boolean()->notNull()->defaultValue(0),
            'patient_id_prefix' => $this->string(16)->notNull()->defaultValue(''),
            'mis_driver' => $this->string(16)->notNull(), // mssql | sybase
            'mis_connection' => $this->string(64)->null(), // имя компонента подключения к МИС в конфиге приложения
            'active' => $this->boolean()->notNull()->defaultValue(1),
        ]);
    }

    public function safeDown()
    {
        $this->dropTable('{{%branch}}');
    }
}
