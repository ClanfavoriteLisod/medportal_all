<?php

use yii\db\Migration;

/** Доступ портала к профилю хранилища: отдельный ключ ТОЛЬКО на чтение (ключ клиники с записью порталу не передаётся) и признак передачи профиля порталу. */
class m261103_100001_storage_profile_portal_access extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%storage_profile}}', true);
        if ($t === null) {
            return;
        }
        if (!isset($t->columns['portal_access_key'])) {
            $this->addColumn('{{%storage_profile}}', 'portal_access_key', $this->string(128)->null());
        }
        if (!isset($t->columns['portal_secret'])) {
            $this->addColumn('{{%storage_profile}}', 'portal_secret', $this->text()->null());
        }
        if (!isset($t->columns['portal_sync'])) {
            $this->addColumn('{{%storage_profile}}', 'portal_sync', $this->boolean()->notNull()->defaultValue(1));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%storage_profile}}', 'portal_sync');
        $this->dropColumn('{{%storage_profile}}', 'portal_secret');
        $this->dropColumn('{{%storage_profile}}', 'portal_access_key');
    }
}
