<?php

use yii\db\Migration;

/**
 * Отдельный этап сжатия снимков (воркер pacs-compress): ход, объём до и после, свои попытки. Повторно безопасна.
 */
class m261111_120004_add_compress_stage_to_pacs_download_job extends Migration
{
    private const COLUMNS = ['compress_done', 'compress_total', 'compress_before', 'compress_after', 'compress_attempts', 'compress_retry_after', 'compress_started_at', 'compress_finished_at', 'compress_engine', 'compress_log'];

    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        $add = [
            'compress_done' => $this->integer()->null(),
            'compress_total' => $this->integer()->null(),
            'compress_before' => $this->bigInteger()->null(),
            'compress_after' => $this->bigInteger()->null(),
            'compress_attempts' => $this->integer()->notNull()->defaultValue(0),
            'compress_retry_after' => $this->integer()->null(),
            'compress_started_at' => $this->integer()->null(),
            'compress_finished_at' => $this->integer()->null(),
            'compress_engine' => $this->string(16)->null(),
            'compress_log' => $this->text()->null(),
        ];
        foreach ($add as $name => $type) {
            if (!isset($table->columns[$name])) {
                $this->addColumn('{{%pacs_download_job}}', $name, $type);
            }
        }
    }

    public function safeDown()
    {
        foreach (array_reverse(self::COLUMNS) as $name) {
            $this->dropColumn('{{%pacs_download_job}}', $name);
        }
    }
}
