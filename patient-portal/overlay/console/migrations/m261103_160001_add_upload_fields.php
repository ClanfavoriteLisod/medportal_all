<?php

use yii\db\Migration;

/** Поля формы отправки (ТЗ П-10, П-11): тип документа, дата, комментарий, модальность и клиника исследования; код причины отказа (пациент может исправить пароль сам). */
class m261103_160001_add_upload_fields extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient_upload}}', true);
        if ($t === null) {
            return;
        }
        foreach (['doc_type' => $this->string(16)->null(), 'doc_date' => $this->date()->null(), 'comment' => $this->string(500)->null(), 'modality' => $this->string(16)->null(),
            'clinic_name' => $this->string(150)->null(), 'reason_code' => $this->string(24)->null()] as $col => $type) {
            if (!isset($t->columns[$col])) {
                $this->addColumn('{{%patient_upload}}', $col, $type);
            }
        }
    }

    public function safeDown()
    {
        foreach (['reason_code', 'clinic_name', 'modality', 'comment', 'doc_date', 'doc_type'] as $col) {
            $this->dropColumn('{{%patient_upload}}', $col);
        }
    }
}
