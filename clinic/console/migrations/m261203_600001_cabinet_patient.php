<?php

use yii\db\Migration;

/**
 * Кабинет создаётся сам при любой публикации пациенту (CabinetAuto). Исключения — в `cabinet_patient`:
 *   refused_* — пациент категорически против портала (кабинет сам не создаётся, при публикации — вопрос);
 *   deleted_* — кабинет удалил сотрудник (сам заново не создаётся, при публикации — вопрос «создать заново?»).
 * Прежние удаления берутся из журнала пациента (событие кабинета `delete`), если кабинета сейчас нет.
 */
class m261203_600001_cabinet_patient extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%cabinet_patient}}', true) === null) {
            $this->createTable('{{%cabinet_patient}}', [
                'patient_id' => $this->integer()->notNull(),
                'refused_at' => $this->integer()->null(),
                'refused_by' => $this->integer()->null(),
                'refused_note' => $this->string(255)->null(),
                'deleted_at' => $this->integer()->null(),
                'deleted_by' => $this->integer()->null(),
                'PRIMARY KEY (patient_id)',
            ]);
            $this->addForeignKey('fk_cabinet_patient_patient', '{{%cabinet_patient}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
        }
        if ($this->db->getTableSchema('{{%patient_event}}', true) !== null) {
            $rows = (new \yii\db\Query())->select(['patient_id', 'at' => 'MAX(e.created_at)'])->from('{{%patient_event}} e')
                ->where(['e.entity' => 'cabinet', 'e.action' => 'delete'])
                ->andWhere(['not exists', (new \yii\db\Query())->from('{{%patient_cabinet}} c')->where('c.patient_id = e.patient_id')])
                ->andWhere(['not exists', (new \yii\db\Query())->from('{{%cabinet_patient}} s')->where('s.patient_id = e.patient_id')])
                ->groupBy('e.patient_id')->all($this->db);
            foreach ($rows as $r) {
                $this->insert('{{%cabinet_patient}}', ['patient_id' => $r['patient_id'], 'deleted_at' => (int) $r['at']]);
            }
        }

        return true;
    }

    public function safeDown()
    {
        $this->dropTable('{{%cabinet_patient}}');

        return true;
    }
}
