<?php

use yii\db\Migration;

/**
 * Журнал активности пациента на портале (входы, неудачи и блокировки, скачивания, просмотры, отправки, смена пароля и ссылки): portal_activity.
 * Заменяет промежуточную таблицу portal_login_event (если она уже создана — её записи переносятся, затем таблица удаляется). Повторно безопасна.
 */
class m261112_210001_create_portal_activity extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%portal_activity}}', true) === null) {
            $this->createTable('{{%portal_activity}}', [
                'id' => $this->bigPrimaryKey()->unsigned(),
                'portal_event_id' => $this->bigInteger()->unsigned()->notNull(), // номер события на портале: повтор не дублируется
                'type' => $this->string(24)->notNull(),
                'patient_id' => $this->integer()->null(), // null — пациента определить не удалось (неудачный вход по неизвестному номеру)
                'uid' => $this->string(64)->null(), // исследование или документ
                'data' => $this->string(512)->null(), // JSON с подробностями
                'created_at' => $this->integer()->unsigned()->notNull(),
            ]);
            $this->createIndex('ux_portal_activity_src', '{{%portal_activity}}', 'portal_event_id', true);
            $this->createIndex('ix_portal_activity_patient', '{{%portal_activity}}', ['patient_id', 'created_at']);
            $this->createIndex('ix_portal_activity_created', '{{%portal_activity}}', 'created_at');
        }
        if ($this->db->getTableSchema('{{%portal_login_event}}', true) !== null) {
            $this->execute(
                "INSERT IGNORE INTO {{%portal_activity}} (portal_event_id, type, patient_id, uid, data, created_at)
                 SELECT portal_event_id, CONCAT('login.', type), patient_id, NULL,
                        JSON_OBJECT('method', method, 'phone', phone, 'ip', ip, 'reason', reason, 'wait', wait_minutes), created_at
                 FROM {{%portal_login_event}}"
            );
            $this->dropTable('{{%portal_login_event}}');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%portal_activity}}');
    }
}
