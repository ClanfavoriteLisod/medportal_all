<?php

use yii\db\Migration;

/** Кто из сотрудников выдал ссылку для входа пациента (patient_cabinet.link_by). Повторно безопасна. */
class m261112_190001_add_link_by_to_patient_cabinet extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($table !== null && !isset($table->columns['link_by'])) {
            $this->addColumn('{{%patient_cabinet}}', 'link_by', $this->integer()->null());
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($table !== null && isset($table->columns['link_by'])) {
            $this->dropColumn('{{%patient_cabinet}}', 'link_by');
        }
    }
}
