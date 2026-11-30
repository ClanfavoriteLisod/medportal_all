<?php

use yii\db\Migration;

/** Пациент убрал отправку на портале: когда это произошло (карточка в клинике показывает «пациент убрал отправку, файл в буфере удалён»). */
class m261127_130001_patient_upload_patient_removed extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient_upload}}', true);
        if ($t !== null && !isset($t->columns['patient_removed_at'])) {
            $this->addColumn('{{%patient_upload}}', 'patient_removed_at', $this->integer()->null());
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient_upload}}', 'patient_removed_at');
    }
}
