<?php

use yii\db\Migration;

/** Согласия пациента (cookies + использование портала и передача данных в хранилище ЕС/США): по записи на версию согласий. Повтор безопасен. */
class m261104_120001_create_patient_consent extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%patient_consent}}', true) !== null) {
            return;
        }
        $this->createTable('{{%patient_consent}}', [
            'id' => $this->primaryKey(),
            'patient_id' => $this->integer()->notNull(),
            'version_hash' => $this->char(32)->notNull(),
            'cookies_at' => $this->integer()->notNull(),
            'terms_at' => $this->integer()->notNull(),
            'ip' => $this->string(45)->null(),
            'user_agent' => $this->string(255)->null(),
        ], 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $this->createIndex('ux_patient_consent_version', '{{%patient_consent}}', ['patient_id', 'version_hash'], true);
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_consent}}');
    }
}
