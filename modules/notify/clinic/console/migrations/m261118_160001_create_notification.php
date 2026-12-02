<?php

use yii\db\Migration;

/**
 * Единая история уведомлений пациентам: SMS и email в одной таблице notification (раньше sms_message и email_message).
 * Одна строка — одно сообщение на событие (исследование готово / новый документ); уникальный ключ не даёт отправить дважды.
 * Строки обеих старых таблиц переносятся как есть (статусы, попытки, ошибки, время), затем старые таблицы удаляются. Повторно безопасна.
 */
class m261118_160001_create_notification extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%notification}}', true) === null) {
            $this->createTable('{{%notification}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'channel' => $this->string(8)->notNull(), // sms | email
                'ref_uid' => $this->string(64)->notNull(), // Study UID исследования или uid документа
                'kind' => $this->string(24)->notNull(), // ready | document (с меткой повтора)
                'address' => $this->string(254)->notNull(), // телефон или email получателя
                'subject' => $this->string(200)->null(), // только у email
                'text' => $this->text()->notNull(),
                'status' => $this->string(16)->notNull()->defaultValue('queued'), // queued | sent | failed
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'error' => $this->text()->null(),
                'created_at' => $this->integer()->notNull(),
                'sent_at' => $this->integer()->null(),
            ]);
            $this->createIndex('ux-notification-once', '{{%notification}}', ['patient_id', 'channel', 'ref_uid', 'kind'], true);
            $this->createIndex('ix-notification-queue', '{{%notification}}', ['channel', 'status', 'retry_after']);
            $this->createIndex('ix-notification-patient', '{{%notification}}', ['patient_id', 'created_at']);
        }
        if ($this->db->getTableSchema('{{%sms_message}}', true) !== null) {
            $this->execute(
                "INSERT IGNORE INTO {{%notification}} (patient_id, channel, ref_uid, kind, address, subject, text, status, attempts, retry_after, error, created_at, sent_at)
                 SELECT patient_id, 'sms', ref_uid, kind, phone, NULL, text, status, attempts, retry_after, error, created_at, sent_at FROM {{%sms_message}}"
            );
            $this->dropTable('{{%sms_message}}');
        }
        if ($this->db->getTableSchema('{{%email_message}}', true) !== null) {
            $this->execute(
                "INSERT IGNORE INTO {{%notification}} (patient_id, channel, ref_uid, kind, address, subject, text, status, attempts, retry_after, error, created_at, sent_at)
                 SELECT patient_id, 'email', ref_uid, kind, email, subject, text, status, attempts, retry_after, error, created_at, sent_at FROM {{%email_message}}"
            );
            $this->dropTable('{{%email_message}}');
        }
    }

    public function safeDown()
    {
        return false; // обратный перенос не предусмотрен
    }
}
