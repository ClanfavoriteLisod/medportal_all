<?php

use yii\db\Migration;

/**
 * Отдельный этап подготовки (воркер pacs-prepare): DICOMDIR и кадры браузерного просмотрщика — свои попытки, ход и журнал.
 * Повторно безопасна.
 */
class m261112_150001_add_prepare_stage_to_pacs_download_job extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        $add = [
            'prepare_done' => $this->integer()->null(),
            'prepare_total' => $this->integer()->null(),
            'prepare_attempts' => $this->integer()->notNull()->defaultValue(0),
            'prepare_retry_after' => $this->integer()->null(),
            'prepare_started_at' => $this->integer()->null(),
            'prepare_finished_at' => $this->integer()->null(),
            'prepare_log' => $this->text()->null(),
        ];
        foreach ($add as $name => $type) {
            if (!isset($table->columns[$name])) {
                $this->addColumn('{{%pacs_download_job}}', $name, $type);
            }
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        foreach (['prepare_log', 'prepare_finished_at', 'prepare_started_at', 'prepare_retry_after', 'prepare_attempts', 'prepare_total', 'prepare_done'] as $name) {
            if (isset($table->columns[$name])) {
                $this->dropColumn('{{%pacs_download_job}}', $name);
            }
        }
    }
}
