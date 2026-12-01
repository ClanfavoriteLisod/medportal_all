<?php

use yii\db\Migration;

/** История действий по исследованию пациента (решения, повторные подтверждения, архив, срок хранения). Повторно безопасна. */
class m261113_100001_create_study_event extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%study_event}}', true) !== null) {
            return;
        }
        $this->createTable('{{%study_event}}', [
            'id' => $this->primaryKey()->unsigned(),
            'patient_id' => $this->integer()->notNull(),
            'study_iuid' => $this->string(64)->notNull(),
            'action' => $this->string(32)->notNull(),
            'detail' => $this->string(500)->null(),
            'user_id' => $this->integer()->null(), // null — система (воркер) или пациент: см. detail
            'created_at' => $this->integer()->unsigned()->notNull(),
        ]);
        $this->createIndex('ix_study_event_study', '{{%study_event}}', ['patient_id', 'study_iuid', 'id']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%study_event}}');
    }
}
