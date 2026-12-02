<?php

use yii\db\Migration;

/**
 * Куда присылать уведомления сотруднику: канал по умолчанию (staff_notify_pref.channel: both | portal | email | none) и переопределения по видам
 * (staff_notify_kind). staff_notification.in_app = 0 — запись только для письма, в колокольчике и списке её нет. Прежний выключатель писем
 * (email = 0) становится каналом «только на портале». Повторно безопасна.
 */
class m261124_120001_staff_notify_channels extends Migration
{
    public function safeUp()
    {
        $n = $this->db->getTableSchema('{{%staff_notification}}', true);
        if ($n !== null && !isset($n->columns['in_app'])) {
            $this->addColumn('{{%staff_notification}}', 'in_app', $this->boolean()->notNull()->defaultValue(true)->after('email_sent_at'));
        }
        $p = $this->db->getTableSchema('{{%staff_notify_pref}}', true);
        if ($p !== null && !isset($p->columns['channel'])) {
            $this->addColumn('{{%staff_notify_pref}}', 'channel', $this->string(8)->notNull()->defaultValue('both'));
            $this->update('{{%staff_notify_pref}}', ['channel' => 'portal'], ['email' => 0]);
        }
        if ($this->db->getTableSchema('{{%staff_notify_kind}}', true) === null) {
            $this->createTable('{{%staff_notify_kind}}', [
                'user_id' => $this->integer()->notNull(),
                'kind' => $this->string(40)->notNull(),
                'channel' => $this->string(8)->notNull(),
                'PRIMARY KEY(user_id, kind)',
            ]);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%staff_notify_kind}}');
        $this->dropColumn('{{%staff_notify_pref}}', 'channel');
        $this->dropColumn('{{%staff_notification}}', 'in_app');
    }
}
