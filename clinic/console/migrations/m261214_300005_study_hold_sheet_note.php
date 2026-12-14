<?php

use yii\db\Migration;

/** Почему строка таблицы врачей не подошла исследованию (study_hold.sheet_note: other_date, several; spec/STUDY-HOLD.md). */
class m261214_300005_study_hold_sheet_note extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%study_hold}}', true)->getColumn('sheet_note') === null) {
            $this->addColumn('{{%study_hold}}', 'sheet_note', $this->string(16)->null()->after('sheet_mismatch'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%study_hold}}', 'sheet_note');
    }
}
