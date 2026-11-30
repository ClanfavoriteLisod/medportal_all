<?php

use yii\db\Migration;

/**
 * Уведомления пациента на портале: patient.email_enabled (рядом с sms_enabled); у обоих по умолчанию выключено — включает администратор клиники или сам пациент
 * в кабинете. Уже заведённые пациенты остаются как были. Повторы миграции безопасны.
 */
class m261116_120001_notify_prefs extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t === null) {
            return;
        }
        if (!isset($t->columns['email_enabled'])) {
            $this->addColumn('{{%patient}}', 'email_enabled', $this->boolean()->notNull()->defaultValue(0));
        }
        if (isset($t->columns['sms_enabled'])) {
            $this->alterColumn('{{%patient}}', 'sms_enabled', $this->boolean()->notNull()->defaultValue(0));
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t !== null && isset($t->columns['email_enabled'])) {
            $this->dropColumn('{{%patient}}', 'email_enabled');
        }
        if ($t !== null && isset($t->columns['sms_enabled'])) {
            $this->alterColumn('{{%patient}}', 'sms_enabled', $this->boolean()->notNull()->defaultValue(1));
        }
    }
}
