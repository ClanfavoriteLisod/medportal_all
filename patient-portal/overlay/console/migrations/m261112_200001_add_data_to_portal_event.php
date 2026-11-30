<?php

use yii\db\Migration;

/** События входа (неудачи и блокировки) несут подробности: portal_event.data (JSON: способ, телефон, адрес, причина, пауза). Повторно безопасна. */
class m261112_200001_add_data_to_portal_event extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%portal_event}}', true);
        if ($t !== null && !isset($t->columns['data'])) {
            $this->addColumn('{{%portal_event}}', 'data', $this->string(512)->null());
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%portal_event}}', true);
        if ($t !== null && isset($t->columns['data'])) {
            $this->dropColumn('{{%portal_event}}', 'data');
        }
    }
}
