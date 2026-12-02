<?php

use yii\db\Migration;

/**
 * Учётки для входа в систему (Backend/Frontend).
 *
 * auth_source — тип входа: 'local' (пароль в нашей БД) или 'ldap' (пароль
 * проверяет каталог, поэтому у доменных пользователей password_hash пуст).
 */
class m260101_000001_create_user_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%user}}', [
            'id' => $this->primaryKey(),
            'username' => $this->string(64)->notNull(),
            'password_hash' => $this->string(255)->null(),
            'auth_key' => $this->string(32)->notNull(),
            'auth_source' => $this->string(16)->notNull()->defaultValue('local'),
            'status' => $this->smallInteger()->notNull()->defaultValue(10)->comment('10 - активен, 0 - отключён'),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);

        $this->createIndex('ux_user_username', '{{%user}}', 'username', true);
    }

    public function safeDown()
    {
        $this->dropTable('{{%user}}');
    }
}
