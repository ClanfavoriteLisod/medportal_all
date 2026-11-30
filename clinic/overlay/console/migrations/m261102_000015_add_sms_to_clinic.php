<?php

use yii\db\Migration;

/**
 * SMS пациенту (ТЗ А-18): индивидуальный выключатель в карточке пациента (по умолчанию выключен; фактически SMS идут, когда включён глобальный sms.enabled)
 * и хеш последних переданных на портал настроек (чтобы передавать их только при изменении).
 */
class m261102_000015_add_sms_to_clinic extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t !== null && !isset($t->columns['sms_enabled'])) {
            $this->addColumn('{{%patient}}', 'sms_enabled', $this->boolean()->notNull()->defaultValue(0));
        }
        $s = $this->db->getTableSchema('{{%portal_server}}', true);
        if ($s !== null && !isset($s->columns['settings_hash'])) {
            $this->addColumn('{{%portal_server}}', 'settings_hash', $this->string(40)->null());
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%portal_server}}', 'settings_hash');
        $this->dropColumn('{{%patient}}', 'sms_enabled');
    }
}
