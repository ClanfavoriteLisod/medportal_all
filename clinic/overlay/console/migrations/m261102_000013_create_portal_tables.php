<?php

use yii\db\Migration;

/**
 * Связь клиники с порталом пациента (ТЗ Син-2, Син-4): подключение (адрес, номер ключа, секрет HMAC — зашифрован) и очередь исходящих команд.
 * Клиника сама ходит на портал по HTTPS; команды уходят строго по порядку и не теряются, если интернета нет.
 */
class m261102_000013_create_portal_tables extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%portal_server}}', true) === null) {
            $this->createTable('{{%portal_server}}', [
                'id' => $this->primaryKey(),
                'url' => $this->string(255)->notNull(),                          // https://portal.example.com
                'key_id' => $this->string(16)->notNull()->defaultValue('1'),     // номер ключа на портале (смена секрета без остановки)
                'secret' => $this->text()->null(),                               // зашифровано (SecretBox)
                'active' => $this->boolean()->notNull()->defaultValue(1),
                'allow_insecure' => $this->boolean()->notNull()->defaultValue(0), // только для разработки: разрешить http://
                'timeout_sec' => $this->integer()->notNull()->defaultValue(20),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ]);
        }
        if ($this->db->getTableSchema('{{%portal_command}}', true) === null) {
            $this->createTable('{{%portal_command}}', [
                'id' => $this->primaryKey(),
                'uid' => $this->string(64)->notNull(),                 // ключ команды: повторная отправка не применяется дважды
                'type' => $this->string(32)->notNull(),
                'payload' => $this->text()->notNull(),                 // JSON
                'entity_key' => $this->string(160)->null(),            // исследование/пациент: свежая команда заменяет ещё не отправленную
                'status' => $this->string(16)->notNull()->defaultValue('queued'), // queued | sent | dead
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'error' => $this->text()->null(),
                'created_at' => $this->integer()->notNull(),
                'sent_at' => $this->integer()->null(),
            ]);
            $this->createIndex('ux-portal_command-uid', '{{%portal_command}}', 'uid', true);
            $this->createIndex('ix-portal_command-status', '{{%portal_command}}', ['status', 'id']);
            $this->createIndex('ix-portal_command-entity', '{{%portal_command}}', ['entity_key', 'status']);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%portal_command}}');
        $this->dropTable('{{%portal_server}}');
    }
}
