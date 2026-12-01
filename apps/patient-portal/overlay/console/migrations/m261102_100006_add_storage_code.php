<?php

use yii\db\Migration;

/** Профиль хранилища, где лежит файл (код из команды клиники): портал берёт нужное хранилище по этому коду. Пусто — хранилище по умолчанию (файл настроек). */
class m261102_100006_add_storage_code extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        foreach ([['{{%study}}', 'archive_storage'], ['{{%document}}', 'storage_code']] as [$table, $col]) {
            $t = $this->db->getTableSchema($table, true);
            if ($t !== null && !isset($t->columns[$col])) {
                $this->addColumn($table, $col, $this->string(32)->null());
            }
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%document}}', 'storage_code');
        $this->dropColumn('{{%study}}', 'archive_storage');
    }
}
