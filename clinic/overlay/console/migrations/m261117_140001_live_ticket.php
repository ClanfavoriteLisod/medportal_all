<?php

use yii\db\Migration;

/**
 * Живые обновления (SSE): одноразовые билеты подключения к хабу событий (`live_ticket`). Билет живёт минуту, в базе только SHA-256,
 * привязан к сотруднику, к списку тем и (для SPA) к адресу сайта. Повторно безопасна.
 */
class m261117_140001_live_ticket extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%live_ticket}}', true) === null) {
            $this->createTable('{{%live_ticket}}', [
                'id' => $this->primaryKey(),
                'ticket_hash' => $this->char(64)->notNull(),
                'user_id' => $this->integer()->notNull(),
                'topics' => $this->text()->notNull(),
                'origin' => $this->string(200)->null(),
                'created_at' => $this->integer()->notNull(),
                'expires_at' => $this->integer()->notNull(),
                'used_at' => $this->integer()->null(),
            ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            $this->createIndex('ux_live_ticket_hash', '{{%live_ticket}}', 'ticket_hash', true);
            $this->createIndex('ix_live_ticket_expires', '{{%live_ticket}}', 'expires_at');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%live_ticket}}');
    }
}
