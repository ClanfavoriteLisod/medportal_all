<?php

use yii\db\Migration;

/** Резервные копии (spec/BACKUP-UPDATE.md, 2.2): база и настройки одним архивом, локально (облако — этап 3). */
class m261204_300002_create_backup_copy extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%backup_copy}}', true) !== null) {
            return;
        }
        $this->createTable('{{%backup_copy}}', [
            'id' => $this->primaryKey(),
            'name' => $this->string(160)->notNull(),
            'kind' => $this->string(24)->notNull()->defaultValue('manual'),
            'label' => $this->string(64)->null(),
            'version' => $this->text()->null(),
            'size' => $this->bigInteger()->notNull()->defaultValue(0),
            'sha256' => $this->string(64)->null(),
            'local_path' => $this->string(500)->null(),
            'remote_key' => $this->string(255)->null(),
            'verified_at' => $this->integer()->null(),
            'verify_result' => $this->string(500)->null(),
            'job_id' => $this->integer()->null(),
            'created_by' => $this->integer()->null(),
            'created_at' => $this->integer()->notNull(),
            'deleted_at' => $this->integer()->null(),
        ]);
        $this->createIndex('ix-backup_copy-created', '{{%backup_copy}}', ['deleted_at', 'created_at']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%backup_copy}}');
    }
}
