<?php

use yii\db\Migration;

/** Документ, взятый из МИС: mis_ref = «<подразделение>:<DocumentID>» — повторно тот же документ не берётся. */
class m261207_400001_document_mis_ref extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_document}}', true);
        if ($t !== null && $t->getColumn('mis_ref') === null && $t->getColumn('source_ref') === null) { // source_ref — уже переименована (m261208_600001)
            $this->addColumn('{{%patient_document}}', 'mis_ref', $this->string(64)->null());
            $this->createIndex('idx_patient_document_mis_ref', '{{%patient_document}}', ['patient_id', 'mis_ref']);
        }
    }

    public function safeDown()
    {
        $this->dropIndex('idx_patient_document_mis_ref', '{{%patient_document}}');
        $this->dropColumn('{{%patient_document}}', 'mis_ref');
    }
}
