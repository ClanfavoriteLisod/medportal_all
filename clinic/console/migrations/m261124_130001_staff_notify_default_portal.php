<?php

use yii\db\Migration;

/**
 * Уведомления сотрудникам по умолчанию — только на портале: колонка по умолчанию меняется на «portal», у всех уже сохранённых настроек канал
 * сбрасывается в «portal», личные настройки по видам убираются. Дальше каждый выбирает сам на странице «Уведомления».
 */
class m261124_130001_staff_notify_default_portal extends Migration
{
    public function safeUp()
    {
        $p = $this->db->getTableSchema('{{%staff_notify_pref}}', true);
        if ($p !== null && isset($p->columns['channel'])) {
            $this->alterColumn('{{%staff_notify_pref}}', 'channel', $this->string(8)->notNull()->defaultValue('portal'));
            $this->update('{{%staff_notify_pref}}', ['channel' => 'portal', 'email' => 0]);
        }
        if ($this->db->getTableSchema('{{%staff_notify_kind}}', true) !== null) {
            $this->delete('{{%staff_notify_kind}}');
        }
        // письма, которые ещё ждут отправки, больше не нужны: уведомление остаётся на портале
        if ($this->db->getTableSchema('{{%staff_notification}}', true) !== null) {
            $this->update('{{%staff_notification}}', ['email_status' => null], ['email_status' => 'queued']);
            $this->update('{{%staff_notification}}', ['in_app' => 1], ['in_app' => 0]);
        }
    }

    public function safeDown()
    {
        return true;
    }
}
