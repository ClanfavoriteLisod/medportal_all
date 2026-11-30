<?php

use yii\db\Migration;

/**
 * Задание скачивания: когда началось ожидание, пока база PACS «догонит» число снимков (PACS уже отдаёт исследование целиком,
 * а num_instances в его базе ещё старое). Ожидание ограничено настройкой pacs.count_wait_min. Повторно безопасна.
 */
class m261117_110001_add_count_wait_to_pacs_download_job extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        if ($table !== null && !isset($table->columns['count_wait_at'])) {
            $this->addColumn('{{%pacs_download_job}}', 'count_wait_at', $this->integer()->null());
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        if ($table !== null && isset($table->columns['count_wait_at'])) {
            $this->dropColumn('{{%pacs_download_job}}', 'count_wait_at');
        }
    }
}
