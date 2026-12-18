<?php

use yii\db\Migration;

/**
 * Объединения карточек в МИС читаются из dbo.MergedPatient (spec/PATIENT-MERGE.md, 16): номер записи — MergedPatientID (merge_mark),
 * одна исходная карточка — одна строка. Прочитанное прежним способом (по dbo.PatientHistory) удаляется и будет прочитано заново:
 * пометки карточек и объединения персон остаются, повтор их не дублирует. Повторный запуск безопасен.
 */
class m261218_700001_mis_card_merge_mark extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%mis_card_merge}}', true);
        if ($t === null || isset($t->columns['merge_mark'])) {
            return;
        }
        $this->delete('{{%mis_card_merge}}');
        $this->dropIndex('ux_mis_card_merge_history', '{{%mis_card_merge}}');
        $this->renameColumn('{{%mis_card_merge}}', 'history_id', 'merge_mark');
        $this->alterColumn('{{%mis_card_merge}}', 'merge_mark', $this->bigInteger()->notNull()->comment('номер записи об объединении в МИС (Doctor Eleks: MergedPatientID)'));
        $this->createIndex('ux_mis_card_merge_source', '{{%mis_card_merge}}', ['branch_id', 'source_pt_id'], true);
        $this->createIndex('ix_mis_card_merge_mark', '{{%mis_card_merge}}', ['branch_id', 'merge_mark']);
        $this->alterColumn('{{%mis_card_merge}}', 'target_pt_id', $this->string(64)->null()->comment('оставшаяся карточка; пусто — в МИС не найдено, куда объединена'));
    }

    public function safeDown()
    {
        return false;
    }
}
