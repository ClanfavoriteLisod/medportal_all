<?php

use yii\db\Migration;

/**
 * Источник видео — сетевой диск (модуль основы «Сетевые диски») с подпапкой или папка на сервере (как раньше, mount_path).
 * Диск, на который ссылается источник, удалить нельзя (RESTRICT).
 */
class m261207_100002_video_source_netshare extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%video_source}}', true);
        if ($t === null || $t->getColumn('netshare_id') !== null) {
            return true;
        }
        $this->addColumn('{{%video_source}}', 'netshare_id', $this->integer()->null()->after('title'));
        $this->addColumn('{{%video_source}}', 'subdir', $this->string(255)->notNull()->defaultValue('')->after('netshare_id'));
        $this->alterColumn('{{%video_source}}', 'mount_path', $this->string(255)->null());
        if ($this->db->getTableSchema('{{%netshare}}', true) !== null) {
            $this->addForeignKey('fk_video_source_netshare', '{{%video_source}}', 'netshare_id', '{{%netshare}}', 'id', 'RESTRICT', 'CASCADE');
        }

        return true;
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%netshare}}', true) !== null) {
            $this->dropForeignKey('fk_video_source_netshare', '{{%video_source}}');
        }
        $this->dropColumn('{{%video_source}}', 'subdir');
        $this->dropColumn('{{%video_source}}', 'netshare_id');

        return true;
    }
}
