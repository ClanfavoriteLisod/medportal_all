<?php

use yii\db\Migration;

/**
 * Журнал действий пациента: признак автоматического действия (patient_event.auto). 1 — сделано системой следом за действием сотрудника
 * (кабинет при первой публикации, адреса из МИС, ссылка для входа, буклет на почту); user_id — кто запустил. Прежние записи — 0.
 */
class m261215_100001_patient_event_auto extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_event}}', true);
        if ($t !== null && !isset($t->columns['auto'])) {
            $this->addColumn('{{%patient_event}}', 'auto', $this->tinyInteger()->notNull()->defaultValue(0)->after('user_id'));
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%patient_event}}', true);
        if ($t !== null && isset($t->columns['auto'])) {
            $this->dropColumn('{{%patient_event}}', 'auto');
        }
    }
}
