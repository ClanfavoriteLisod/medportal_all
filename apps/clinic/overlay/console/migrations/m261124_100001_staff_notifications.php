<?php

use yii\db\Migration;

/**
 * Уведомления сотрудникам: staff_notification (по строке на получателя; мед.администраторам и IT), staff_contact (email из LDAP; в Core у пользователя
 * email нет) и staff_notify_pref (личный выключатель писем). Повторно безопасна.
 */
class m261124_100001_staff_notifications extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%staff_notification}}', true) === null) {
            $this->createTable('{{%staff_notification}}', [
                'id' => $this->primaryKey(),
                'user_id' => $this->integer()->notNull(),
                'audience' => $this->string(10)->notNull(), // medadmin | it
                'kind' => $this->string(40)->notNull(),
                'severity' => $this->string(10)->notNull(), // info | success | warning | danger
                'params' => $this->text()->null(), // JSON: данные для текста (подставляются при показе, на языке пользователя)
                'patient_id' => $this->integer()->null(),
                'study_iuid' => $this->string(128)->null(),
                'dedupe_key' => $this->string(190)->null(),
                'created_at' => $this->integer()->notNull(),
                'read_at' => $this->integer()->null(),
                'email_status' => $this->string(10)->null(), // queued | sent | failed; null — письмо не требовалось
                'email_attempts' => $this->smallInteger()->notNull()->defaultValue(0),
                'email_error' => $this->string(500)->null(),
                'email_sent_at' => $this->integer()->null(),
            ]);
            $this->createIndex('idx_staff_notification_user', '{{%staff_notification}}', ['user_id', 'read_at', 'id']);
            $this->createIndex('idx_staff_notification_dedupe', '{{%staff_notification}}', ['dedupe_key', 'user_id', 'created_at']);
            $this->createIndex('idx_staff_notification_email', '{{%staff_notification}}', ['email_status', 'id']);
        }
        if ($this->db->getTableSchema('{{%staff_contact}}', true) === null) {
            $this->createTable('{{%staff_contact}}', [
                'user_id' => $this->integer()->notNull(),
                'email' => $this->string(190)->null(),
                'checked_at' => $this->integer()->null(), // когда последний раз спрашивали каталог
                'PRIMARY KEY(user_id)',
            ]);
        }
        if ($this->db->getTableSchema('{{%staff_notify_pref}}', true) === null) {
            $this->createTable('{{%staff_notify_pref}}', [
                'user_id' => $this->integer()->notNull(),
                'email' => $this->boolean()->notNull()->defaultValue(true),
                'PRIMARY KEY(user_id)',
            ]);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%staff_notify_pref}}');
        $this->dropTable('{{%staff_contact}}');
        $this->dropTable('{{%staff_notification}}');
    }
}
