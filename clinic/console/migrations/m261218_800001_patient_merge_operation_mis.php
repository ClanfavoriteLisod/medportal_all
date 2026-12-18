<?php

use yii\db\Migration;

/**
 * Операция объединения персон: mis_merged — объединено по решению МИС, личность не сравнивается и на следующих фазах (spec/PATIENT-MERGE.md, 16);
 * clinic_error_code — настоящая причина отказа клиники при применении (портал отвечает общим clinic_validation_failed). Повторный запуск безопасен.
 */
class m261218_800001_patient_merge_operation_mis extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_merge_operation}}', true);
        if ($t === null) {
            return;
        }
        if (!isset($t->columns['mis_merged'])) {
            $this->addColumn('{{%patient_merge_operation}}', 'mis_merged', $this->boolean()->notNull()->defaultValue(false)->comment('объединено по решению МИС: личность не сравнивается'));
        }
        if (!isset($t->columns['clinic_error_code'])) {
            $this->addColumn('{{%patient_merge_operation}}', 'clinic_error_code', $this->string(64)->null()->comment('причина отказа клиники при применении'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient_merge_operation}}', 'clinic_error_code');
        $this->dropColumn('{{%patient_merge_operation}}', 'mis_merged');
    }
}
