<?php

use yii\db\Migration;

/**
 * Email-уведомления пациенту: адрес — в кабинете (patient_cabinet.notify_email, на портал не передаётся), индивидуальный выключатель — у пациента
 * (patient.email_enabled, по умолчанию выключен; письма идут, если включён и глобальный email.enabled), очередь писем email_message
 * (одно письмо на событие: исследование готово / новый документ). Повторы миграции безопасны.
 */
class m261116_110001_add_email_notifications extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $c = $this->db->getTableSchema('{{%patient_cabinet}}', true);
        if ($c !== null && !isset($c->columns['notify_email'])) {
            $this->addColumn('{{%patient_cabinet}}', 'notify_email', $this->string(254)->null());
        }
        $p = $this->db->getTableSchema('{{%patient}}', true);
        if ($p !== null && !isset($p->columns['email_enabled'])) {
            $this->addColumn('{{%patient}}', 'email_enabled', $this->boolean()->notNull()->defaultValue(0));
        }
        if ($this->db->getTableSchema('{{%email_message}}', true) === null) {
            $this->createTable('{{%email_message}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'ref_uid' => $this->string(64)->notNull(), // Study UID исследования или uid документа
                'kind' => $this->string(16)->notNull(), // ready | document
                'email' => $this->string(254)->notNull(),
                'subject' => $this->string(200)->notNull(),
                'text' => $this->text()->notNull(),
                'status' => $this->string(16)->notNull()->defaultValue('queued'), // queued | sent | failed
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'error' => $this->text()->null(),
                'created_at' => $this->integer()->notNull(),
                'sent_at' => $this->integer()->null(),
            ]);
            $this->createIndex('ux-email_message-once', '{{%email_message}}', ['patient_id', 'ref_uid', 'kind'], true);
            $this->createIndex('ix-email_message-status', '{{%email_message}}', ['status', 'retry_after']);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%email_message}}');
        $this->dropColumn('{{%patient}}', 'email_enabled');
        $this->dropColumn('{{%patient_cabinet}}', 'notify_email');
    }
}
