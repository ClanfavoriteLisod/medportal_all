<?php

use yii\db\Migration;

/**
 * Ссылка для входа пациента хранится в клинике (зашифрованной, SecretBox), чтобы мед.администратор мог её показать в любой момент и войти
 * в кабинет пациента. Поле только в базе клиники; на портале по-прежнему лежит лишь SHA-256 ключа. Повторно безопасна.
 */
class m261112_160001_add_link_key_to_patient_cabinet extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($table !== null && !isset($table->columns['link_key_enc'])) {
            $this->addColumn('{{%patient_cabinet}}', 'link_key_enc', $this->text()->null());
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($table !== null && isset($table->columns['link_key_enc'])) {
            $this->dropColumn('{{%patient_cabinet}}', 'link_key_enc');
        }
    }
}
