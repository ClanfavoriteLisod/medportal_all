<?php

use yii\db\Migration;

/**
 * Номер для SMS-уведомлений — отдельное поле кабинета (patient_cabinet.notify_phone); телефон-логин (phone) остаётся только для входа и привязки кабинета.
 * Там, где SMS пациенту уже были включены, номер для SMS = прежний телефон кабинета (чтобы они не пропали). Повторы миграции безопасны.
 */
class m261116_130001_add_notify_phone extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $c = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($c !== null && !isset($c->columns['notify_phone'])) {
            $this->addColumn('{{%patient_cabinet}}', 'notify_phone', $this->string(20)->null());
        }
        $this->execute('UPDATE {{%patient_cabinet}} c JOIN {{%patient}} p ON p.id = c.patient_id SET c.notify_phone = c.phone WHERE c.notify_phone IS NULL AND c.phone IS NOT NULL AND c.phone <> \'\' AND p.sms_enabled = 1');
    }

    public function safeDown()
    {
        $c = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($c !== null && isset($c->columns['notify_phone'])) {
            $this->dropColumn('{{%patient_cabinet}}', 'notify_phone');
        }
    }
}
