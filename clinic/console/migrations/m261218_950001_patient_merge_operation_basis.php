<?php

use yii\db\Migration;

/**
 * Основание объединения персон (spec/PATIENT-MERGE.md, 16–17): mis_merge — объединено в МИС, archive_link — связь в старой (архивной) МИС;
 * пусто — связь в рабочей МИС. Повторный запуск безопасен.
 */
class m261218_950001_patient_merge_operation_basis extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_merge_operation}}', true);
        if ($t !== null && !isset($t->columns['basis'])) {
            $this->addColumn('{{%patient_merge_operation}}', 'basis', $this->string(32)->null()->comment('основание: mis_merge, archive_link; пусто — связь в рабочей МИС'));
            $this->update('{{%patient_merge_operation}}', ['basis' => 'mis_merge'], ['mis_merged' => 1]);
            $this->createIndex('ix_patient_merge_operation_basis', '{{%patient_merge_operation}}', ['basis', 'source_patient_id', 'target_patient_id']);
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient_merge_operation}}', 'basis');
    }
}
