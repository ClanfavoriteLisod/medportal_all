<?php

use yii\db\Migration;

/**
 * Подключение к PACS (dcm4chee 2.x, только чтение) хранится в БД и правится в backend (Система → PACS) — как подключения
 * к МИС подразделений. Пароль зашифрован (SecretBox), в открытом виде не хранится.
 */
class m261102_000005_create_pacs_server_table extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120'); // чужая открытая транзакция не должна вешать миграцию навсегда
        if ($this->db->getTableSchema('{{%pacs_server}}', true) !== null) {
            return;
        }
        $this->createTable('{{%pacs_server}}', [
            'id' => $this->primaryKey(),
            'name' => $this->string(64)->notNull()->defaultValue('PACS'),
            'dsn' => $this->string(255)->notNull(),
            'username' => $this->string(128)->null(),
            'password' => $this->text()->null(),
            'active' => $this->boolean()->notNull()->defaultValue(1),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
    }

    public function safeDown()
    {
        $this->dropTable('{{%pacs_server}}');
    }
}
