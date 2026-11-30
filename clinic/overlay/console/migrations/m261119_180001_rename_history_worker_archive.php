<?php

use yii\db\Migration;

/**
 * Таблицы историй воркеров называются history_worker_<воркер>: след удалённых архивов study_archive_log → history_worker_archive.
 * Если миграция создания уже выполнена со старым именем, таблица переименовывается; иначе ничего не делается.
 */
class m261119_180001_rename_history_worker_archive extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%study_archive_log}}', true) !== null && $this->db->getTableSchema('{{%history_worker_archive}}', true) === null) {
            $this->renameTable('{{%study_archive_log}}', '{{%history_worker_archive}}');
            $this->execute('ALTER TABLE {{%history_worker_archive}} RENAME INDEX idx_study_archive_log_removed TO idx_history_worker_archive_removed');
        }
    }

    public function safeDown()
    {
        return true;
    }
}
