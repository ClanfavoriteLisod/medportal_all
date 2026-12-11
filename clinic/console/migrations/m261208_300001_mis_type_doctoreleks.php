<?php

use yii\db\Migration;

/** Тип МИС Doctor Eleks: код `doctorelex` → `doctoreleks` (правильное название). */
class m261208_300001_mis_type_doctoreleks extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%branch}}', true)?->getColumn('mis_type') !== null) {
            $this->update('{{%branch}}', ['mis_type' => 'doctoreleks'], ['mis_type' => 'doctorelex']);
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%branch}}', true)?->getColumn('mis_type') !== null) {
            $this->update('{{%branch}}', ['mis_type' => 'doctorelex'], ['mis_type' => 'doctoreleks']);
        }
    }
}
