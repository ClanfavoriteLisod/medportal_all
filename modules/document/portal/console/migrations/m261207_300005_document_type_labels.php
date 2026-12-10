<?php

use yii\db\Migration;

/** Портал: подписи типа документа из списка «Типы документов» клиники (JSON язык => подпись); null — встроенный тип, подпись из словаря портала. */
class m261207_300005_document_type_labels extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%document}}', true);
        if ($t !== null && $t->getColumn('type_labels') === null) {
            $this->addColumn('{{%document}}', 'type_labels', $this->text()->null()->after('doc_type'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%document}}', 'type_labels');
    }
}
