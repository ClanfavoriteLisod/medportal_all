<?php

use yii\db\Migration;

/** Последняя строка таблицы врачей (study_hold_sheet.last_row): читаются только последние строки, а не вся таблица (spec/STUDY-HOLD.md). */
class m261214_300006_study_hold_sheet_last_row extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%study_hold_sheet}}', true)->getColumn('last_row') === null) {
            $this->addColumn('{{%study_hold_sheet}}', 'last_row', $this->integer()->null());
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%study_hold_sheet}}', 'last_row');
    }
}
