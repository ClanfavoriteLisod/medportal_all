<?php

use yii\db\Migration;

/**
 * Журнал последних открытых пациентов по сотрудникам: одна строка на пару (сотрудник, пациент), метка — когда сотрудник открывал карточку
 * в последний раз. В поле поиска пациентов пустому полю показываются 5 последних (PatientRecent). Повторно безопасна.
 */
class m261118_170001_create_patient_recent extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%patient_recent}}', true) === null) {
            $this->createTable('{{%patient_recent}}', [
                'user_id' => $this->integer()->notNull(),
                'patient_id' => $this->integer()->notNull(),
                'opened_at' => $this->integer()->notNull(),
                'PRIMARY KEY(user_id, patient_id)',
            ]);
            $this->createIndex('ix-patient_recent-user-opened', '{{%patient_recent}}', ['user_id', 'opened_at']);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_recent}}');
    }
}
