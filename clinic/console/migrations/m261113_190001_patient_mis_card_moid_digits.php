<?php

use yii\db\Migration;

/**
 * Цифровая часть ИД карточки (BK102330 → 102330) в вычисляемых столбцах с индексами: поиск по числу без приставки
 * (/patients/search?q=102330) идёт по индексу, а не перебором таблицы. Значения считает база (STORED), импорт их не пишет.
 * Повторный запуск безопасен.
 */
class m261113_190001_patient_mis_card_moid_digits extends Migration
{
    private const COLUMNS = ['mis_moid_digits' => 'mis_moid', 'branch_moid_digits' => 'branch_moid'];

    public function safeUp()
    {
        $card = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        foreach (self::COLUMNS as $name => $source) {
            if ($card->getColumn($name) === null) {
                $this->execute("ALTER TABLE {{%patient_mis_card}} ADD COLUMN `$name` VARCHAR(64) AS (REGEXP_REPLACE(`$source`, '[^0-9]', '')) STORED");
            }
        }
        $existing = array_column($this->db->createCommand('SHOW INDEX FROM {{%patient_mis_card}}')->queryAll(), 'Key_name');
        foreach (array_keys(self::COLUMNS) as $name) {
            if (!in_array("ix-patient_mis_card-$name", $existing, true)) {
                $this->createIndex("ix-patient_mis_card-$name", '{{%patient_mis_card}}', $name);
            }
        }
    }

    public function safeDown()
    {
        foreach (array_keys(self::COLUMNS) as $name) {
            $this->dropIndex("ix-patient_mis_card-$name", '{{%patient_mis_card}}');
            $this->dropColumn('{{%patient_mis_card}}', $name);
        }
    }
}
