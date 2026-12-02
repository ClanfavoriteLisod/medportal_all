<?php

use yii\db\Migration;

/**
 * Очередь SMS пациентам (ТЗ А-10, А-18): SMS отправляет клиника (воркер sms-sender), на портале фоновых процессов нет. Одно сообщение на событие
 * (исследование готово / новый документ): уникальный ключ не даёт отправить дважды при повторах.
 */
class m261102_000018_create_sms_message extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%sms_message}}', true) === null) {
            $this->createTable('{{%sms_message}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'ref_uid' => $this->string(64)->notNull(), // Study UID исследования или uid документа
                'kind' => $this->string(16)->notNull(), // ready | document
                'phone' => $this->string(20)->notNull(),
                'text' => $this->string(500)->notNull(),
                'status' => $this->string(16)->notNull()->defaultValue('queued'), // queued | sent | failed
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'error' => $this->text()->null(),
                'created_at' => $this->integer()->notNull(),
                'sent_at' => $this->integer()->null(),
            ]);
            $this->createIndex('ux-sms_message-once', '{{%sms_message}}', ['patient_id', 'ref_uid', 'kind'], true);
            $this->createIndex('ix-sms_message-status', '{{%sms_message}}', ['status', 'retry_after']);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%sms_message}}');
    }
}
