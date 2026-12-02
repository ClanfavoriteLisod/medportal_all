<?php

use yii\db\Migration;

/**
 * Источники видео процедур (spec/MODULES.md, 7.1): общие папки кабинетов, подключённые к серверу клиники только на чтение
 * (`setup-video-share.sh`). `video_source_workplace` — каким рабочим местам источник виден; нет строк — всем.
 */
class m261203_300001_create_video_source extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%video_source}}', true) === null) {
            $this->createTable('{{%video_source}}', [
                'id' => $this->primaryKey(),
                'title' => $this->string(128)->notNull(),
                'share_path' => $this->string(255)->notNull()->defaultValue(''),
                'mount_path' => $this->string(255)->notNull(),
                'extensions' => $this->string(128)->notNull()->defaultValue('mp4,mov,mkv,avi,ts,mts'),
                'min_age_minutes' => $this->integer()->notNull()->defaultValue(5),
                'name_patterns' => $this->text()->null(),
                'enabled' => $this->boolean()->notNull()->defaultValue(true),
                'checked_at' => $this->integer()->null(),
                'check_ok' => $this->boolean()->null(),
                'check_message' => $this->string(512)->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ]);
        }
        if ($this->db->getTableSchema('{{%video_source_workplace}}', true) === null) {
            $this->createTable('{{%video_source_workplace}}', [
                'source_id' => $this->integer()->notNull(),
                'workplace_id' => $this->integer()->notNull(),
                'PRIMARY KEY (source_id, workplace_id)',
            ]);
            $this->addForeignKey('fk_video_source_workplace_source', '{{%video_source_workplace}}', 'source_id', '{{%video_source}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey('fk_video_source_workplace_workplace', '{{%video_source_workplace}}', 'workplace_id', '{{%workplace}}', 'id', 'CASCADE', 'CASCADE');
        }

        return true;
    }

    public function safeDown()
    {
        $this->dropTable('{{%video_source_workplace}}');
        $this->dropTable('{{%video_source}}');

        return true;
    }
}
