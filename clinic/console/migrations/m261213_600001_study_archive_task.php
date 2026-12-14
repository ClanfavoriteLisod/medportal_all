<?php

use yii\db\Migration;

/**
 * Архив исследования для портала делается задачей (spec/TASKS.md, задача #1 «Выгрузка подтверждённого исследования»): архив помнит задачу (task_id),
 * задания скачивания у такого архива нет (job_id пусто). Архивы прежнего пути остаются с job_id, их доделывают прежние воркеры.
 */
class m261213_600001_study_archive_task extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%study_archive}}', true);
        if ($t === null) {
            return;
        }
        if (!$t->columns['job_id']->allowNull) {
            $this->alterColumn('{{%study_archive}}', 'job_id', $this->integer()->null());
        }
        if (!isset($t->columns['task_id'])) {
            $this->addColumn('{{%study_archive}}', 'task_id', $this->integer()->null()->after('job_id'));
            $this->createIndex('ix-study_archive-task', '{{%study_archive}}', 'task_id');
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix-study_archive-task', '{{%study_archive}}');
        $this->dropColumn('{{%study_archive}}', 'task_id');
    }
}
