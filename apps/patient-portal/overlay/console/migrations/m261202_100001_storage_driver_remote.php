<?php

use yii\db\Migration;

/** Драйвер профиля хранилища «clinic» переименован в «remote» (RemoteStorage: подписанные ссылки на файлы другого сервера). Прежнее имя код ещё понимает. */
class m261202_100001_storage_driver_remote extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%storage_profile}}', true) !== null) {
            $this->update('{{%storage_profile}}', ['driver' => 'remote'], ['driver' => 'clinic']);
        }
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%storage_profile}}', true) !== null) {
            $this->update('{{%storage_profile}}', ['driver' => 'clinic'], ['driver' => 'remote']);
        }
    }
}
