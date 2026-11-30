<?php

use yii\db\Migration;

/**
 * Системные настройки (раздел 12 ТЗ): то, что нельзя зашивать в код. Список ключей, типы и значения
 * по умолчанию — в common/config/settings-schema.php; в таблице хранятся только изменённые значения.
 */
class m261030_000001_create_setting_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%setting}}', [
            'name' => $this->string(64)->notNull(),
            'value' => $this->text()->null(),
            'updated_at' => $this->dateTime()->notNull(),
            'updated_by' => $this->integer()->null(),
            'PRIMARY KEY(name)',
        ]);
    }

    public function safeDown()
    {
        $this->dropTable('{{%setting}}');
    }
}
