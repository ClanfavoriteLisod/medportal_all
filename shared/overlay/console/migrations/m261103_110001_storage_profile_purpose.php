<?php

use yii\db\Migration;

/** Назначение профиля хранилища: main — основное (архивы исследований и документы), buffer — буфер (отправки пациентов). Активный профиль — свой для каждого назначения. */
class m261103_110001_storage_profile_purpose extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%storage_profile}}', true);
        if ($t !== null && !isset($t->columns['purpose'])) {
            $this->addColumn('{{%storage_profile}}', 'purpose', $this->string(16)->notNull()->defaultValue('main'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%storage_profile}}', 'purpose');
    }
}
