<?php

use yii\db\Migration;

/**
 * Видео процедуры помнит задачу, которой обрабатывается (spec/TASKS.md, задача #3): только для справки и показа; пусто — прежний путь (воркеры video-copy, video-prepare, video-upload).
 */
class m261213_500001_video_record_task extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%video_record}}', true);
        if ($t !== null && !isset($t->columns['task_id'])) {
            $this->addColumn('{{%video_record}}', 'task_id', $this->integer()->null()->after('patient_id'));
            $this->createIndex('ix-video_record-task', '{{%video_record}}', 'task_id');
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix-video_record-task', '{{%video_record}}');
        $this->dropColumn('{{%video_record}}', 'task_id');
    }
}
