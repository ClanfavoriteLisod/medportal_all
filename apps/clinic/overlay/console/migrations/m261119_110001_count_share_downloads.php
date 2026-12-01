<?php

use yii\db\Migration;

/**
 * Скачивания архива по ссылке раньше попадали только в журнал активности и не увеличивали счётчик «Открыто».
 * Догоняем счётчик: к нему прибавляется число скачиваний по ссылкам из журнала активности.
 * Миграция выполняется один раз.
 */
class m261119_110001_count_share_downloads extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%portal_activity}}', true) === null || $this->db->getTableSchema('{{%study_archive}}', true) === null) {
            return;
        }
        $rows = (new \yii\db\Query())->select(['patient_id', 'uid', 'n' => 'COUNT(*)', 'last' => 'MAX(created_at)', 'first' => 'MIN(created_at)'])
            ->from('{{%portal_activity}}')->where(['type' => 'share.download'])->andWhere(['not', ['patient_id' => null]])->groupBy(['patient_id', 'uid'])->all($this->db);
        foreach ($rows as $r) {
            $id = (new \yii\db\Query())->select('id')->from('{{%study_archive}}')->where(['patient_id' => $r['patient_id'], 'study_iuid' => $r['uid'], 'status' => 'ready', 'upload_status' => 'uploaded'])->orderBy(['id' => SORT_DESC])->scalar($this->db);
            if ($id === false || $id === null) {
                continue;
            }
            $this->execute('UPDATE {{%study_archive}} SET open_count = open_count + :n, first_open_at = COALESCE(first_open_at, :f), last_open_at = GREATEST(COALESCE(last_open_at, 0), :l) WHERE id = :id', [':n' => (int) $r['n'], ':f' => (int) $r['first'], ':l' => (int) $r['last'], ':id' => (int) $id]);
        }
    }

    public function safeDown()
    {
    }
}
