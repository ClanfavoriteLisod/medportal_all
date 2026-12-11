<?php

use yii\db\Migration;

/** Откуда ссылка на исследование: patient — поделился пациент, clinic — ссылку выдала клиника пациенту без кабинета. Повторно безопасна. */
class m261118_180001_portal_share_source extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%portal_share}}', true)->getColumn('source') === null) {
            $this->addColumn('{{%portal_share}}', 'source', $this->string(16)->notNull()->defaultValue('patient')->after('study_uid'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%portal_share}}', 'source');
    }
}
