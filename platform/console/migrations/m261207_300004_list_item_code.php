<?php

use yii\db\Migration;

/** Модуль «Списки»: вид «Значения» — у элемента код (по нему значение хранится в данных, например тип документа) и подпись с переводами. */
class m261207_300004_list_item_code extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%list_item}}', true);
        if ($t !== null && $t->getColumn('code') === null) {
            $this->addColumn('{{%list_item}}', 'code', $this->string(64)->null()->after('ref_id'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%list_item}}', 'code');
    }
}
