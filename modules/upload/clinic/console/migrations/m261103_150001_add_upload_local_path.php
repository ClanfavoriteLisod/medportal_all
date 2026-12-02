<?php

use yii\db\Migration;

/** Проверенный файл отправки хранится на сервере клиники (имя файла в каталоге upload-spool), а не скачивается из S3 второй раз при просмотре медадмином. */
class m261103_150001_add_upload_local_path extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient_upload}}', true);
        if ($t !== null && !isset($t->columns['local_path'])) {
            $this->addColumn('{{%patient_upload}}', 'local_path', $this->string(128)->null());
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient_upload}}', 'local_path');
    }
}
