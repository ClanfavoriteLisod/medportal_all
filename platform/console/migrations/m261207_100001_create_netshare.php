<?php

use yii\db\Migration;

/** Сетевые диски (модуль основы «Сетевые диски»): общие папки файловых серверов, которые служба <проект>-ops подключает сама. */
class m261207_100001_create_netshare extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%netshare}}', true) !== null) {
            return;
        }
        $this->createTable('{{%netshare}}', [
            'id' => $this->primaryKey(),
            'code' => $this->string(32)->notNull()->unique(),
            'title' => $this->string(128)->notNull(),
            'share' => $this->string(255)->notNull(),
            'domain' => $this->string(128)->notNull()->defaultValue(''),
            'username' => $this->string(128)->notNull()->defaultValue(''),
            'password' => $this->text()->null(),
            'mode' => $this->string(2)->notNull()->defaultValue('ro'),
            'smb_version' => $this->string(8)->notNull()->defaultValue(''),
            'enabled' => $this->boolean()->notNull()->defaultValue(true),
            'checked_at' => $this->integer()->null(),
            'check_ok' => $this->boolean()->null(),
            'check_message' => $this->string(512)->null(),
            'created_at' => $this->integer()->notNull(),
            'updated_at' => $this->integer()->notNull(),
        ]);
    }

    public function safeDown()
    {
        $this->dropTable('{{%netshare}}');
    }
}
