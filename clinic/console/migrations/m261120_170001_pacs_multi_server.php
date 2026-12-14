<?php

use yii\db\Migration;

/**
 * Несколько серверов PACS (на время переезда и дальше).
 *  - pacs_server.priority — порядок серверов (при скачивании и выборе источника исследования, что на нескольких серверах);
 *  - pacs_server.download_threads — число одновременных скачиваний с этого сервера (раньше — общая настройка pacs.download_threads);
 *  - pacs_receiver.server_id — у каждого сервера свой список приёмников (занятость считается по серверу);
 *  - pacs_download_job.pacs_server_id — сервер, с которого скачивается исследование; fallback_used — запасной сервер уже пробовали;
 *  - каталоги скачивания и архивов уходят из pacs_server в общие настройки pacs.spool_dir и pacs.archive_dir.
 * Существующие записи привязываются к первому серверу. Повторно безопасна.
 */
class m261120_170001_pacs_multi_server extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $server = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($server === null) {
            return;
        }
        $firstId = (int) $this->db->createCommand('SELECT id FROM {{%pacs_server}} ORDER BY id LIMIT 1')->queryScalar();

        // каталоги — в общие настройки (значение первого сервера, если задано)
        $hasSetting = $this->db->getTableSchema('{{%setting}}', true) !== null;
        foreach (['spool_dir' => 'pacs.spool_dir', 'archive_dir' => 'pacs.archive_dir'] as $col => $name) {
            if (!isset($server->columns[$col])) {
                continue;
            }
            $val = $firstId > 0 ? trim((string) $this->db->createCommand("SELECT $col FROM {{%pacs_server}} WHERE id = :id", [':id' => $firstId])->queryScalar()) : '';
            if ($hasSetting && $val !== '' && !(new \yii\db\Query())->from('{{%setting}}')->where(['name' => $name])->exists($this->db)) {
                $this->insert('{{%setting}}', ['name' => $name, 'value' => $val, 'updated_at' => date('Y-m-d H:i:s')]);
            }
            $this->dropColumn('{{%pacs_server}}', $col);
        }

        if (!isset($server->columns['priority'])) {
            $this->addColumn('{{%pacs_server}}', 'priority', $this->integer()->notNull()->defaultValue(0));
            $this->execute('UPDATE {{%pacs_server}} SET priority = id');
        }
        if (!isset($server->columns['download_threads'])) {
            $threads = 3;
            if ($hasSetting) {
                $v = (new \yii\db\Query())->select('value')->from('{{%setting}}')->where(['name' => 'pacs.download_threads'])->scalar($this->db);
                if ($v !== false && (int) $v > 0) {
                    $threads = (int) $v;
                }
            }
            $this->addColumn('{{%pacs_server}}', 'download_threads', $this->integer()->notNull()->defaultValue(3));
            $this->update('{{%pacs_server}}', ['download_threads' => $threads]);
            if ($hasSetting) {
                $this->delete('{{%setting}}', ['name' => 'pacs.download_threads']);
            }
        }

        $rcv = $this->db->getTableSchema('{{%pacs_receiver}}', true);
        if ($rcv !== null && !isset($rcv->columns['server_id'])) {
            $this->addColumn('{{%pacs_receiver}}', 'server_id', $this->integer()->null()->after('id'));
            if ($firstId > 0) {
                $this->update('{{%pacs_receiver}}', ['server_id' => $firstId]);
            }
            $this->createIndex('ix-pacs_receiver-server', '{{%pacs_receiver}}', 'server_id');
        }

        $job = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        if ($job !== null && !isset($job->columns['pacs_server_id'])) {
            $this->addColumn('{{%pacs_download_job}}', 'pacs_server_id', $this->integer()->null());
            $this->addColumn('{{%pacs_download_job}}', 'fallback_used', $this->boolean()->notNull()->defaultValue(0));
            if ($firstId > 0) {
                $this->update('{{%pacs_download_job}}', ['pacs_server_id' => $firstId]);
            }
        }
    }

    public function safeDown()
    {
        $job = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        if ($job !== null && isset($job->columns['pacs_server_id'])) {
            $this->dropColumn('{{%pacs_download_job}}', 'fallback_used');
            $this->dropColumn('{{%pacs_download_job}}', 'pacs_server_id');
        }
        $rcv = $this->db->getTableSchema('{{%pacs_receiver}}', true);
        if ($rcv !== null && isset($rcv->columns['server_id'])) {
            $this->dropIndex('ix-pacs_receiver-server', '{{%pacs_receiver}}');
            $this->dropColumn('{{%pacs_receiver}}', 'server_id');
        }
        $server = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($server !== null && isset($server->columns['priority'])) {
            $this->dropColumn('{{%pacs_server}}', 'download_threads');
            $this->dropColumn('{{%pacs_server}}', 'priority');
            $this->addColumn('{{%pacs_server}}', 'spool_dir', $this->string(255)->notNull()->defaultValue(''));
            $this->addColumn('{{%pacs_server}}', 'archive_dir', $this->string(255)->notNull()->defaultValue(''));
        }
    }
}
