<?php

use yii\db\Migration;

/**
 * SMS и email пациенту по умолчанию выключены: у новых пациентов patient.sms_enabled и patient.email_enabled = 0 (включает администратор клиники или сам пациент
 * на портале). Уже заведённые пациенты остаются как были. Повторы миграции безопасны.
 */
class m261116_120001_notify_off_by_default extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        foreach (['sms_enabled', 'email_enabled'] as $col) {
            if ($t !== null && isset($t->columns[$col])) {
                $this->alterColumn('{{%patient}}', $col, $this->boolean()->notNull()->defaultValue(0));
            }
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%patient}}', true);
        foreach (['sms_enabled', 'email_enabled'] as $col) {
            if ($t !== null && isset($t->columns[$col])) {
                $this->alterColumn('{{%patient}}', $col, $this->boolean()->notNull()->defaultValue(1));
            }
        }
    }
}
