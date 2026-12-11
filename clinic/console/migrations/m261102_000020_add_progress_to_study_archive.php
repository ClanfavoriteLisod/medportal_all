<?php

use yii\db\Migration;

/** Ход упаковки и выгрузки архива в процентах (для страницы «Воркеры и очереди» и карточки пациента). */
class m261102_000020_add_progress_to_study_archive extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%study_archive}}', true);
        if ($t !== null && !isset($t->columns['progress'])) {
            $this->addColumn('{{%study_archive}}', 'progress', $this->smallInteger()->null());
        }
        if ($t !== null && !isset($t->columns['upload_progress'])) {
            $this->addColumn('{{%study_archive}}', 'upload_progress', $this->smallInteger()->null());
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%study_archive}}', 'upload_progress');
        $this->dropColumn('{{%study_archive}}', 'progress');
    }
}
