<?php

use yii\db\Migration;

/**
 * События для клиники (Син-12, Син-13): пациент скачал архив, открыл документ, попросил подготовить исследование заново. Клиника сама забирает их по номеру.
 * Заодно: у исследования флаг «можно запросить заново» и время заявки. Повторный запуск безопасен.
 */
class m261104_100001_create_portal_event extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%portal_event}}', true) === null) {
            $this->createTable('{{%portal_event}}', [
                'id' => $this->bigPrimaryKey()->unsigned(),
                'type' => $this->string(24)->notNull(),
                'patient_id' => $this->integer()->notNull(),
                'uid' => $this->string(64)->notNull(),
                'created_at' => $this->integer()->unsigned()->notNull(),
            ]);
            $this->createIndex('ix_portal_event_patient_type', '{{%portal_event}}', ['patient_id', 'type', 'created_at']);
            $this->createIndex('ix_portal_event_created', '{{%portal_event}}', 'created_at');
        }
        $t = $this->db->getTableSchema('{{%study}}', true);
        if ($t !== null) {
            if (!isset($t->columns['can_rebuild'])) {
                $this->addColumn('{{%study}}', 'can_rebuild', $this->boolean()->notNull()->defaultValue(false));
            }
            if (!isset($t->columns['rebuild_requested_at'])) {
                $this->addColumn('{{%study}}', 'rebuild_requested_at', $this->integer()->unsigned()->null());
            }
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%study}}', 'rebuild_requested_at');
        $this->dropColumn('{{%study}}', 'can_rebuild');
        $this->dropTable('{{%portal_event}}');
    }
}
