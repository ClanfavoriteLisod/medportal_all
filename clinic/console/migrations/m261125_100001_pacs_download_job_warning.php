<?php

use yii\db\Migration;

/**
 * Предупреждение к заданию скачивания: исследование принято без части служебных объектов (SR/PR/KO), которые PACS не отдал («SR: 2, PR: 1»).
 * Повторно безопасна.
 */
class m261125_100001_pacs_download_job_warning extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        if ($t !== null && !isset($t->columns['warning'])) {
            $this->addColumn('{{%pacs_download_job}}', 'warning', $this->string(255)->null());
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%pacs_download_job}}', true);
        if ($t !== null && isset($t->columns['warning'])) {
            $this->dropColumn('{{%pacs_download_job}}', 'warning');
        }
    }
}
