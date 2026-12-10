<?php

use yii\db\Migration;

/**
 * Заявки на системные работы (spec/BACKUP-UPDATE.md, 1.1): резервная копия, проверка, восстановление, обновление, откат, проверка исполнителя.
 * Backend только ставит заявку; выполняет исполнитель (служба от root на сервере или cron на хостинге) — по одной за раз.
 */
class m261204_300001_create_system_job extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%system_job}}', true) !== null) {
            return;
        }
        $this->createTable('{{%system_job}}', [
            'id' => $this->primaryKey(),
            'type' => $this->string(32)->notNull(),
            'params' => $this->text()->null(),
            'status' => $this->string(16)->notNull()->defaultValue('queued'),
            'step' => $this->string(255)->null(),
            'log' => 'MEDIUMTEXT NULL',
            'result' => $this->text()->null(),
            'run_after' => $this->integer()->null(),
            'created_by' => $this->integer()->null(),
            'created_at' => $this->integer()->notNull(),
            'started_at' => $this->integer()->null(),
            'finished_at' => $this->integer()->null(),
            'heartbeat_at' => $this->integer()->null(),
        ]);
        $this->createIndex('ix-system_job-status', '{{%system_job}}', ['status', 'id']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%system_job}}');
    }
}
