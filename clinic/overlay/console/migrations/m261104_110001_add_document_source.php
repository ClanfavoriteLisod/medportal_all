<?php

use yii\db\Migration;

/** Документ в документах пациента может быть от клиники или от самого пациента (принятая мед.администратором отправка): источник и ссылка на отправку. Повтор безопасен. */
class m261104_110001_add_document_source extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient_document}}', true);
        if ($t === null) {
            return;
        }
        if (!isset($t->columns['source'])) {
            $this->execute("ALTER TABLE {{%patient_document}} ADD COLUMN source VARCHAR(12) NOT NULL DEFAULT 'clinic'");
        }
        if (!isset($t->columns['upload_id'])) {
            $this->execute('ALTER TABLE {{%patient_document}} ADD COLUMN upload_id INT NULL');
        }
    }

    public function safeDown()
    {
        $this->execute('ALTER TABLE {{%patient_document}} DROP COLUMN upload_id');
        $this->execute('ALTER TABLE {{%patient_document}} DROP COLUMN source');
    }
}
