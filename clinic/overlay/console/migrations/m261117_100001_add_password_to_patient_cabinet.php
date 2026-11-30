<?php

use yii\db\Migration;

/**
 * Временный пароль, выданный мед.администратором, хранится в клинике (зашифрованный, SecretBox), чтобы его можно было показать в любой момент.
 * Когда пациент меняет пароль на портале, сохранённый пароль стирается, а время смены пишется в password_changed_at (сам пароль пациента клинике
 * неизвестен). На портал по-прежнему уходит только хеш. Поля только в базе клиники. Повторно безопасна.
 */
class m261117_100001_add_password_to_patient_cabinet extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($table !== null && !isset($table->columns['password_enc'])) {
            $this->addColumn('{{%patient_cabinet}}', 'password_enc', $this->text()->null());
        }
        if ($table !== null && !isset($table->columns['password_changed_at'])) {
            $this->addColumn('{{%patient_cabinet}}', 'password_changed_at', $this->integer()->null());
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        foreach (['password_enc', 'password_changed_at'] as $col) {
            if ($table !== null && isset($table->columns[$col])) {
                $this->dropColumn('{{%patient_cabinet}}', $col);
            }
        }
    }
}
