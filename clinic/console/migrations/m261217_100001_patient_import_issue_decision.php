<?php

use yii\db\Migration;

/**
 * Ручная проверка проблемных карточек МИС (spec/PATIENT-MERGE.md, раздел 13.1): решение сотрудника у проблемы
 * (привязать / отдельная персона / пропустить / повторить, кто, когда, комментарий) и пары персон «разные люди» (patient_distinct,
 * patient_a < patient_b): импорт и объединение такие пары не сводят. Повторно безопасна.
 */
class m261217_100001_patient_import_issue_decision extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_import_issue}}', true);
        foreach ([
            'decision' => $this->string(16)->null(),
            'decided_by' => $this->integer()->null(),
            'decided_at' => $this->integer()->null(),
            'decision_note' => $this->string(1000)->null(),
        ] as $col => $type) {
            if ($t !== null && $t->getColumn($col) === null) {
                $this->addColumn('{{%patient_import_issue}}', $col, $type);
            }
        }
        if ($this->db->getTableSchema('{{%patient_distinct}}', true) === null) {
            $this->createTable('{{%patient_distinct}}', [
                'patient_a' => $this->integer()->notNull(),
                'patient_b' => $this->integer()->notNull(),
                'note' => $this->string(1000)->null(),
                'created_by' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'PRIMARY KEY(patient_a, patient_b)',
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
            $this->createIndex('ix-patient_distinct-b', '{{%patient_distinct}}', 'patient_b');
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_distinct}}');
        foreach (['decision', 'decided_by', 'decided_at', 'decision_note'] as $col) {
            $this->dropColumn('{{%patient_import_issue}}', $col);
        }
    }
}
