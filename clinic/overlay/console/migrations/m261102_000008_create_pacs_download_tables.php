<?php

use yii\db\Migration;

/**
 * Скачивание исследований из PACS (ТЗ И-5, И-12, И-13): список приёмников (у каждого свой AE Title и порт, регистрируются в PACS)
 * и очередь заданий. Параллельные скачивания: каждый поток берёт свободный приёмник и качает в свою временную папку.
 * Отменяет прежний вариант с одним приёмником (local_aet, receiver_port в pacs_server).
 */
class m261102_000008_create_pacs_download_tables extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120'); // чужая открытая транзакция не должна вешать миграцию навсегда
        $server = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($server !== null) {
            foreach (['local_aet', 'receiver_port'] as $old) {
                if (isset($server->columns[$old])) {
                    $this->dropColumn('{{%pacs_server}}', $old);
                }
            }
            if (!isset($server->columns['dcmqr_path'])) {
                $this->addColumn('{{%pacs_server}}', 'dcmqr_path', $this->string(255)->notNull()->defaultValue('dcmqr'));
            }
        }

        if ($this->db->getTableSchema('{{%pacs_receiver}}', true) === null) {
            $this->createTable('{{%pacs_receiver}}', [
                'id' => $this->primaryKey(),
                'aet' => $this->string(16)->notNull(),
                'port' => $this->integer()->notNull(),
                'active' => $this->boolean()->notNull()->defaultValue(1),
                'busy_job_id' => $this->integer()->null(), // занят заданием: два потока один приёмник не делят
                'locked_at' => $this->integer()->null(),
            ]);
            $this->createIndex('ux-pacs_receiver-aet', '{{%pacs_receiver}}', 'aet', true);
            $this->createIndex('ux-pacs_receiver-port', '{{%pacs_receiver}}', 'port', true);
        }

        if ($this->db->getTableSchema('{{%pacs_download_job}}', true) === null) {
            $this->createTable('{{%pacs_download_job}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->null(),
                'study_iuid' => $this->string(128)->notNull(),
                'status' => $this->string(16)->notNull()->defaultValue('queued'), // queued | running | done | error | cancelled
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'receiver_id' => $this->integer()->null(),
                'dir' => $this->string(255)->null(),            // временная папка с принятыми файлами
                'files_expected' => $this->integer()->null(),
                'files_got' => $this->integer()->null(),
                'bytes' => $this->bigInteger()->null(),
                'error' => $this->text()->null(),
                'log' => $this->text()->null(),                 // точная команда и вывод утилиты (И-15)
                'created_by' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'started_at' => $this->integer()->null(),
                'finished_at' => $this->integer()->null(),
            ]);
            $this->createIndex('ix-pacs_download_job-status', '{{%pacs_download_job}}', ['status', 'retry_after']);
            $this->createIndex('ix-pacs_download_job-iuid', '{{%pacs_download_job}}', 'study_iuid');
            $this->createIndex('ix-pacs_download_job-patient', '{{%pacs_download_job}}', 'patient_id');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%pacs_download_job}}');
        $this->dropTable('{{%pacs_receiver}}');
    }
}
