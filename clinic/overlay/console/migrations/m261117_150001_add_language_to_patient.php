<?php

use yii\db\Migration;

/**
 * Язык пациента: patient.language (uk-UA, ru-RU, en-US; пусто — украинский по умолчанию). Его выбирает сам пациент в шапке портала;
 * клиника получает выбор событием notify.prefs и пишет письма и SMS на этом языке. Повторы миграции безопасны.
 */
class m261117_150001_add_language_to_patient extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t !== null && !isset($t->columns['language'])) {
            $this->addColumn('{{%patient}}', 'language', $this->string(5)->null());
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t !== null && isset($t->columns['language'])) {
            $this->dropColumn('{{%patient}}', 'language');
        }
    }
}
