<?php

use yii\db\Migration;

/** Идентификатор загрузки по частям у Cloudflare R2 длиннее 255 символов: столбец расширен (TEXT). Повторно безопасна. */
class m261119_150001_widen_multipart_id extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $col = $this->db->getTableSchema('{{%patient_upload}}', true)->getColumn('multipart_id');
        if ($col !== null && $col->type !== 'text') {
            $this->alterColumn('{{%patient_upload}}', 'multipart_id', $this->text()->null());
        }
    }

    public function safeDown()
    {
        $this->alterColumn('{{%patient_upload}}', 'multipart_id', $this->string(255)->null());
    }
}
