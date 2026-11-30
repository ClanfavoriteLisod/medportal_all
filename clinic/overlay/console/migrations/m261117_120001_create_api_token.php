<?php

use yii\db\Migration;

/**
 * Токены API кабинетов (/api/v1): токен доступа и refresh-токен хранятся хешами (SHA-256), по одному ряду на вход
 * с устройства; отзыв — revoked_at. Повторно безопасна.
 */
class m261117_120001_create_api_token extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%api_token}}', true) !== null) {
            return;
        }
        $this->createTable('{{%api_token}}', [
            'id' => $this->primaryKey(),
            'user_id' => $this->integer()->notNull(),
            'access_hash' => $this->char(64)->notNull(),
            'refresh_hash' => $this->char(64)->notNull(),
            'access_expires_at' => $this->integer()->notNull(),
            'refresh_expires_at' => $this->integer()->notNull(),
            'device' => $this->string(120)->null(),
            'ip' => $this->string(45)->null(),
            'created_at' => $this->integer()->notNull(),
            'last_used_at' => $this->integer()->null(),
            'revoked_at' => $this->integer()->null(),
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->createIndex('ux_api_token_access', '{{%api_token}}', 'access_hash', true);
        $this->createIndex('ux_api_token_refresh', '{{%api_token}}', 'refresh_hash', true);
        $this->createIndex('ix_api_token_user', '{{%api_token}}', ['user_id', 'revoked_at']);
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%api_token}}', true) !== null) {
            $this->dropTable('{{%api_token}}');
        }
    }
}
