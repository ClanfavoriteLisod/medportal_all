<?php

use yii\db\Migration;

/** Пароль ZIP-архива, указанный пациентом (зашифрован SecretBox): нужен для проверки и показывается медадмину, пока отправка не рассмотрена. */
class m261103_140001_add_upload_password extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient_upload}}', true);
        if ($t !== null && !isset($t->columns['archive_password'])) {
            $this->addColumn('{{%patient_upload}}', 'archive_password', $this->text()->null());
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient_upload}}', 'archive_password');
    }
}
