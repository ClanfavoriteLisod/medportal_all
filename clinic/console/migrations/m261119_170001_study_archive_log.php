<?php

use yii\db\Migration;

/**
 * История архивов исследований: запись архива удаляется вместе с самим архивом (отзыв публикации, срок хранения, удаление
 * администратором), а воркеры «Упаковка архивов» и «Выгрузка в хранилище» показывают историю по этой записи.
 * Теперь при удалении в эту таблицу остаётся строка «что за архив, чем закончилась упаковка и выгрузка, когда и почему удалён».
 */
class m261119_170001_study_archive_log extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%history_worker_archive}}', true) !== null) {
            return;
        }
        $this->createTable('{{%history_worker_archive}}', [
            'id' => $this->primaryKey(),
            'archive_id' => $this->integer()->notNull(),
            'job_id' => $this->integer()->null(),
            'patient_id' => $this->integer()->null(),
            'study_iuid' => $this->string(128)->notNull(),
            'name' => $this->string(255)->null(),
            'size' => $this->bigInteger()->null(),
            'status' => $this->string(16)->notNull(),
            'upload_status' => $this->string(16)->notNull(),
            'error' => $this->text()->null(),
            'upload_error' => $this->text()->null(),
            'created_at' => $this->integer()->notNull(),
            'finished_at' => $this->integer()->null(),
            'uploaded_at' => $this->integer()->null(),
            'removed_at' => $this->integer()->notNull(),
            'reason' => $this->string(255)->null(),
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->createIndex('idx_history_worker_archive_removed', '{{%history_worker_archive}}', 'removed_at');
    }

    public function safeDown()
    {
        $this->dropTable('{{%history_worker_archive}}');
    }
}
