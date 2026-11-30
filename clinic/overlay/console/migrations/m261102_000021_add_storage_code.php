<?php

use yii\db\Migration;

/** Профиль хранилища, в которое выгружен архив или документ (storage_profile.code). Пусто — прежнее хранилище из файла настроек (записи до появления профилей). */
class m261102_000021_add_storage_code extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        foreach (['{{%study_archive}}', '{{%patient_document}}'] as $table) {
            $t = $this->db->getTableSchema($table, true);
            if ($t !== null && !isset($t->columns['storage_code'])) {
                $this->addColumn($table, 'storage_code', $this->string(32)->null());
            }
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient_document}}', 'storage_code');
        $this->dropColumn('{{%study_archive}}', 'storage_code');
    }
}
