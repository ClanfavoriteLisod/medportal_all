<?php

use yii\db\Migration;

/** Метка «надіслано вами» у документа, который пациент сам прислал и мед.администратор принял. Повтор безопасен. */
class m261104_110001_add_document_from_patient extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%document}}', true);
        if ($t !== null && !isset($t->columns['from_patient'])) {
            $this->addColumn('{{%document}}', 'from_patient', $this->boolean()->notNull()->defaultValue(false));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%document}}', 'from_patient');
    }
}
