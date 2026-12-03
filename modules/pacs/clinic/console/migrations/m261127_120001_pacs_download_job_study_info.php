<?php

use yii\db\Migration;

/**
 * Данные исследования в самом задании скачивания (ИД пациента в PACS, модальности, дата исследования): подпись в списках воркеров
 * не зависит от решения мед.администратора и не ходит в PACS. Повторно безопасна.
 */
class m261127_120001_pacs_download_job_study_info extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        if ($t === null) {
            return;
        }
        if (!isset($t->columns['pat_id'])) {
            $this->addColumn('{{%pacs_download_job}}', 'pat_id', $this->string(64)->null());
        }
        if (!isset($t->columns['modality'])) {
            $this->addColumn('{{%pacs_download_job}}', 'modality', $this->string(64)->null());
        }
        if (!isset($t->columns['study_datetime'])) {
            $this->addColumn('{{%pacs_download_job}}', 'study_datetime', $this->dateTime()->null());
        }
        // уже созданные задания: данные берём из решений мед.администратора, где они есть
        if ($this->db->getTableSchema('{{%patient_study_approval}}', true) !== null) {
            $this->execute('UPDATE {{%pacs_download_job}} j JOIN {{%patient_study_approval}} a ON a.study_iuid = j.study_iuid '
                . 'SET j.pat_id = a.pacs_pat_id, j.modality = a.modality, j.study_datetime = a.study_datetime WHERE j.pat_id IS NULL');
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        foreach (['pat_id', 'modality', 'study_datetime'] as $c) {
            if ($t !== null && isset($t->columns[$c])) {
                $this->dropColumn('{{%pacs_download_job}}', $c);
            }
        }
    }
}
