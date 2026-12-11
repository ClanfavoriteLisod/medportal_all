<?php

use yii\db\Migration;

/** Состояние воркеров (для страницы «Воркеры и очереди» в backend): когда запущен, когда был последний проход, последняя ошибка. */
class m261102_000019_create_worker_state extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%worker_state}}', true) === null) {
            $this->createTable('{{%worker_state}}', [
                'name' => $this->string(64)->notNull(),
                'host' => $this->string(128)->null(),
                'pid' => $this->integer()->null(),
                'started_at' => $this->integer()->null(),
                'stopped_at' => $this->integer()->null(), // корректная остановка (SIGTERM); при сбое питания остаётся пусто, воркер определится по молчанию
                'busy_since' => $this->integer()->null(), // идёт проход (например, долгое скачивание)
                'last_tick_at' => $this->integer()->null(),
                'last_ok_at' => $this->integer()->null(),
                'last_error' => $this->text()->null(),
                'last_error_at' => $this->integer()->null(),
                'ticks' => $this->integer()->notNull()->defaultValue(0),
                'errors' => $this->integer()->notNull()->defaultValue(0),
                'interval_sec' => $this->integer()->null(),
                'PRIMARY KEY(name)',
            ]);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%worker_state}}');
    }
}
