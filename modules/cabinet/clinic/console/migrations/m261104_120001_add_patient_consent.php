<?php

use yii\db\Migration;

/** Согласие пациента, полученное с портала: версия (md5) и время. Нужно, чтобы не выгружать исследования и документы без согласия. Повтор безопасен. */
class m261104_120001_add_patient_consent extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t === null) {
            return;
        }
        if (!isset($t->columns['consent_hash'])) {
            $this->execute('ALTER TABLE {{%patient}} ADD COLUMN consent_hash CHAR(32) NULL');
        }
        if (!isset($t->columns['consent_at'])) {
            $this->execute('ALTER TABLE {{%patient}} ADD COLUMN consent_at INT NULL');
        }
    }

    public function safeDown()
    {
        $this->execute('ALTER TABLE {{%patient}} DROP COLUMN consent_at');
        $this->execute('ALTER TABLE {{%patient}} DROP COLUMN consent_hash');
    }
}
