<?php

use yii\db\Migration;

/** Откуда ссылка на исследование: patient — поделился пациент, clinic — выдала клиника пациенту без кабинета. Повторно безопасна. */
class m261118_180001_study_share_source extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%study_share}}', true)->getColumn('source') === null) {
            $this->addColumn('{{%study_share}}', 'source', $this->string(16)->notNull()->defaultValue('patient')->after('study_uid'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%study_share}}', 'source');
    }
}
