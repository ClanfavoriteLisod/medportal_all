<?php

use yii\db\Migration;

/** Индекс по ФИО карточки: поиск по началу ФИО (/patients/search?q=) идёт по нему. Повторный запуск безопасен. */
class m261113_180001_patient_mis_card_fullname_index extends Migration
{
    public function safeUp()
    {
        $existing = array_column($this->db->createCommand('SHOW INDEX FROM {{%patient_mis_card}}')->queryAll(), 'Key_name');
        if (!in_array('ix-patient_mis_card-fullname', $existing, true)) {
            $this->createIndex('ix-patient_mis_card-fullname', '{{%patient_mis_card}}', 'fullname');
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix-patient_mis_card-fullname', '{{%patient_mis_card}}');
    }
}
