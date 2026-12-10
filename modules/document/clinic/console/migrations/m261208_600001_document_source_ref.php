<?php

use yii\db\Migration;

/** Ссылка на документ во внешнем источнике — общая для всех модулей-источников: patient_document.mis_ref → source_ref (у МИС — «<подразделение>:<DocumentID>»). */
class m261208_600001_document_source_ref extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_document}}', true);
        if ($t === null || $t->getColumn('source_ref') !== null) {
            return;
        }
        if ($t->getColumn('mis_ref') !== null) {
            try {
                $this->dropIndex('idx_patient_document_mis_ref', '{{%patient_document}}');
            } catch (\Throwable) {
            }
            $this->renameColumn('{{%patient_document}}', 'mis_ref', 'source_ref');
        } else {
            $this->addColumn('{{%patient_document}}', 'source_ref', $this->string(64)->null());
        }
        $this->createIndex('idx_patient_document_source_ref', '{{%patient_document}}', ['patient_id', 'source', 'source_ref']);
    }

    public function safeDown()
    {
        $this->dropIndex('idx_patient_document_source_ref', '{{%patient_document}}');
        $this->renameColumn('{{%patient_document}}', 'source_ref', 'mis_ref');
        $this->createIndex('idx_patient_document_mis_ref', '{{%patient_document}}', ['patient_id', 'mis_ref']);
    }
}
