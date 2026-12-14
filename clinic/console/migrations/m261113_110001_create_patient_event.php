<?php

use yii\db\Migration;

/** Единый журнал событий по исследованиям и документам пациента (patient_event); записи прежней study_event переносятся. Повторно безопасна. */
class m261113_110001_create_patient_event extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%patient_event}}', true) === null) {
            $this->createTable('{{%patient_event}}', [
                'id' => $this->primaryKey()->unsigned(),
                'patient_id' => $this->integer()->notNull(),
                'entity' => $this->string(16)->notNull(), // study | document
                'entity_key' => $this->string(64)->notNull(), // study_iuid или id документа
                'action' => $this->string(32)->notNull(),
                'detail' => $this->string(500)->null(),
                'user_id' => $this->integer()->null(),
                'created_at' => $this->integer()->unsigned()->notNull(),
            ]);
            $this->createIndex('ix_patient_event_entity', '{{%patient_event}}', ['patient_id', 'entity', 'entity_key', 'id']);
        }
        if ($this->db->getTableSchema('{{%study_event}}', true) !== null) {
            $this->execute("INSERT INTO {{%patient_event}} (patient_id, entity, entity_key, action, detail, user_id, created_at) SELECT patient_id, 'study', study_iuid, action, detail, user_id, created_at FROM {{%study_event}} ORDER BY id");
            $this->dropTable('{{%study_event}}');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_event}}');
    }
}
