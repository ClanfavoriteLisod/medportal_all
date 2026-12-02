<?php

use yii\db\Migration;

/**
 * Контакты для уведомлений пациента на портале: patient.notify_phone (номер для SMS, отдельно от телефона-логина) и patient.notify_email (адрес для писем).
 * Их передаёт клиника, пациент может изменить сам в кабинете (изменение уходит клинике событием). Повторы миграции безопасны.
 */
class m261116_130001_add_notify_contacts extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t === null) {
            return;
        }
        if (!isset($t->columns['notify_phone'])) {
            $this->addColumn('{{%patient}}', 'notify_phone', $this->string(20)->null());
        }
        if (!isset($t->columns['notify_email'])) {
            $this->addColumn('{{%patient}}', 'notify_email', $this->string(254)->null());
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%patient}}', true);
        foreach (['notify_email', 'notify_phone'] as $col) {
            if ($t !== null && isset($t->columns[$col])) {
                $this->dropColumn('{{%patient}}', $col);
            }
        }
    }
}
