<?php

use yii\db\Migration;

/** Документ из МИС, которого нет в карточке, в выгрузке для рентгенолога (spec/DOCUMENTS.md, 5а; spec/MIS-DOCS.md, часть 5): подразделение и № документа в МИС. */
class m261216_800001_study_export_document_mis extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%study_export_document}}', true);
        if ($t !== null && !isset($t->columns['mis_doc_id'])) {
            $this->addColumn('{{%study_export_document}}', 'mis_branch_id', $this->integer()->null()->comment('документ МИС не из карточки: подразделение'));
            $this->addColumn('{{%study_export_document}}', 'mis_doc_id', $this->bigInteger()->null()->comment('документ МИС не из карточки: № в МИС (PDF собирается при упаковке)'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%study_export_document}}', 'mis_doc_id');
        $this->dropColumn('{{%study_export_document}}', 'mis_branch_id');
    }
}
