<?php

use yii\db\Migration;

/** Докачка большого ZIP (ТЗ П-12): идентификатор загрузки по частям в хранилище и размер части. */
class m261103_170001_add_upload_multipart extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient_upload}}', true);
        if ($t === null) {
            return;
        }
        foreach (['multipart_id' => $this->string(255)->null(), 'part_size' => $this->integer()->unsigned()->null()] as $col => $type) {
            if (!isset($t->columns[$col])) {
                $this->addColumn('{{%patient_upload}}', $col, $type);
            }
        }
    }

    public function safeDown()
    {
        foreach (['part_size', 'multipart_id'] as $col) {
            $this->dropColumn('{{%patient_upload}}', $col);
        }
    }
}
