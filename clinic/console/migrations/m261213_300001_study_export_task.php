<?php

use yii\db\Migration;

/**
 * Выгрузка для описания помнит задачу, которой сделана (spec/TASKS.md, раздел 4в): только для справки и показа хода по шагам.
 * Удалили задачу при уборке — ссылка остаётся пустой по смыслу, срок хранения выгрузки идёт дальше.
 */
class m261213_300001_study_export_task extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%study_export}}', true);
        if ($t !== null && !isset($t->columns['task_id'])) {
            $this->addColumn('{{%study_export}}', 'task_id', $this->integer()->null()->after('patient_id'));
            $this->createIndex('ix-study_export-task', '{{%study_export}}', 'task_id');
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix-study_export-task', '{{%study_export}}');
        $this->dropColumn('{{%study_export}}', 'task_id');
    }
}
