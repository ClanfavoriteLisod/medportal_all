<?php

use yii\db\Migration;

/**
 * Переводы названия видео: video_record.titles (JSON {uk, ru, en}) — клиника передаёт их, если название взято из списка
 * «Частые названия процедур»; пациент видит название на своём языке. Повторы миграции безопасны.
 */
class m261214_200001_video_titles extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%video_record}}', true);
        if ($t !== null && !isset($t->columns['titles'])) {
            $this->addColumn('{{%video_record}}', 'titles', $this->text()->null()->after('title'));
        }
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%video_record}}', true);
        if ($t !== null && isset($t->columns['titles'])) {
            $this->dropColumn('{{%video_record}}', 'titles');
        }
    }
}
