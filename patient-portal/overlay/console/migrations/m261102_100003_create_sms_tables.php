<?php

use yii\db\Migration;

/**
 * SMS пациентам (ТЗ А-10, А-18): на портале только индивидуальный выключатель пациента (patient.sms_enabled).
 * Очередь SMS ведёт клиника (таблица notification), на портале её нет.
 */
class m261102_100003_create_sms_tables extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t !== null && !isset($t->columns['sms_enabled'])) {
            $this->addColumn('{{%patient}}', 'sms_enabled', $this->boolean()->notNull()->defaultValue(0));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient}}', 'sms_enabled');
    }
}
