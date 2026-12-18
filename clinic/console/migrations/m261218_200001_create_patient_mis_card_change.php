<?php

use yii\db\Migration;

/**
 * История изменений карточки пациента из МИС (spec/PATIENT-CARD-HISTORY.md): одна запись — одно сохранение карточки с отличиями
 * (changes — JSON {поле: [было, стало]}); kind: added / changed / moved; source: import / archive / decision / merge. Хранится без срока.
 */
class m261218_200001_create_patient_mis_card_change extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%patient_mis_card_change}}', true) !== null) {
            return;
        }
        $this->createTable('{{%patient_mis_card_change}}', [
            'id' => $this->bigPrimaryKey(),
            'patient_id' => $this->integer()->notNull(),
            'card_id' => $this->integer()->null(),
            'branch_id' => $this->integer()->notNull(),
            'mis_pt_id' => $this->string(64)->notNull(),
            'kind' => $this->string(16)->notNull(),
            'changes' => $this->text()->notNull(),
            'source' => $this->string(16)->notNull(),
            'dlc' => $this->string(40)->null(),
            'created_at' => $this->integer()->notNull(),
        ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
        $this->createIndex('ix-patient_mis_card_change-patient', '{{%patient_mis_card_change}}', ['patient_id', 'created_at']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_mis_card_change}}');
    }
}
