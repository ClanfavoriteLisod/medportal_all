<?php

use yii\db\Migration;

/**
 * Уведомление «один раз» — теперь на каждый адрес: у кабинета может быть несколько адресов для писем, и письмо об одном событии
 * уходит на каждый. Уникальный индекс `(patient_id, channel, ref_uid, kind)` → `(patient_id, channel, ref_uid, kind, address)`.
 */
class m261203_400002_notification_once_per_address extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%notification}}', true);
        if ($t === null) {
            return true;
        }
        $indexes = $this->db->getSchema()->findUniqueIndexes($t);
        if (isset($indexes['ux-notification-once'])) {
            if (in_array('address', $indexes['ux-notification-once'], true)) {
                return true;
            }
            $this->dropIndex('ux-notification-once', '{{%notification}}');
        }
        $this->createIndex('ux-notification-once', '{{%notification}}', ['patient_id', 'channel', 'ref_uid', 'kind', 'address'], true);

        return true;
    }

    public function safeDown()
    {
        $this->dropIndex('ux-notification-once', '{{%notification}}');
        $this->createIndex('ux-notification-once', '{{%notification}}', ['patient_id', 'channel', 'ref_uid', 'kind'], true);

        return true;
    }
}
