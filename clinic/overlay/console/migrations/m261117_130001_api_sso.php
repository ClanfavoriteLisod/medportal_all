<?php

use yii\db\Migration;

/**
 * Вход в API через домен (SSO): одноразовые коды обмена на токены (`api_sso_code`) и две колонки в `api_token`:
 * `key_hash` — хеш auth_key сотрудника на момент выдачи (смена пароля или перегенерация ключа закрывает все его токены сразу)
 * и `via` — как выполнен вход (password | sso; от этого зависит срок refresh-токена). Повторно безопасна.
 */
class m261117_130001_api_sso extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $token = $this->db->getTableSchema('{{%api_token}}', true);
        if ($token !== null && !isset($token->columns['key_hash'])) {
            $this->addColumn('{{%api_token}}', 'key_hash', $this->char(64)->null()->after('refresh_hash'));
        }
        if ($token !== null && !isset($token->columns['via'])) {
            $this->addColumn('{{%api_token}}', 'via', $this->string(10)->notNull()->defaultValue('password')->after('key_hash'));
        }
        if ($this->db->getTableSchema('{{%api_sso_code}}', true) === null) {
            $this->createTable('{{%api_sso_code}}', [
                'id' => $this->primaryKey(),
                'code_hash' => $this->char(64)->notNull(),
                'user_id' => $this->integer()->notNull(),
                'origin' => $this->string(200)->notNull(),
                'created_at' => $this->integer()->notNull(),
                'expires_at' => $this->integer()->notNull(),
                'used_at' => $this->integer()->null(),
            ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $this->createIndex('ux_api_sso_code_hash', '{{%api_sso_code}}', 'code_hash', true);
            $this->createIndex('ix_api_sso_code_expires', '{{%api_sso_code}}', 'expires_at');
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%api_sso_code}}', true) !== null) {
            $this->dropTable('{{%api_sso_code}}');
        }
        $token = $this->db->getTableSchema('{{%api_token}}', true);
        if ($token !== null && isset($token->columns['via'])) {
            $this->dropColumn('{{%api_token}}', 'via');
        }
        if ($token !== null && isset($token->columns['key_hash'])) {
            $this->dropColumn('{{%api_token}}', 'key_hash');
        }
    }
}
