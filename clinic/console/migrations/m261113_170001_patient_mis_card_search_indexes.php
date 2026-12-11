<?php

use yii\db\Migration;

/** Индексы для поиска карточек (/patients/search): по ИД карточки, по ссылке на первичную и по дате рождения. Повторный запуск безопасен. */
class m261113_170001_patient_mis_card_search_indexes extends Migration
{
    private const INDEXES = [
        'ix-patient_mis_card-mis_moid' => 'mis_moid',
        'ix-patient_mis_card-branch_moid_only' => 'branch_moid',
        'ix-patient_mis_card-dob' => 'dob',
    ];

    public function safeUp()
    {
        $existing = array_column($this->db->createCommand('SHOW INDEX FROM {{%patient_mis_card}}')->queryAll(), 'Key_name');
        foreach (self::INDEXES as $name => $column) {
            if (!in_array($name, $existing, true)) {
                $this->createIndex($name, '{{%patient_mis_card}}', $column);
            }
        }
    }

    public function safeDown()
    {
        foreach (array_keys(self::INDEXES) as $name) {
            $this->dropIndex($name, '{{%patient_mis_card}}');
        }
    }
}
