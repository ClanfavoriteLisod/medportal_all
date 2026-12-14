<?php

use yii\db\Migration;

/**
 * Сроки хранения видео процедур (spec/MODULES.md, 7.6): как у архивов и документов — состояние по сроку (скрыто / удалено / бессрочно),
 * автопродления и счётчик обращений пациента (смотрел или скачивал — для варианта «продлить, если не смотрел»).
 */
class m261204_200001_video_retention extends Migration
{
    private const COLS = [
        'retention_state' => 'VARCHAR(16) NULL',
        'retention_at' => 'INT NULL',
        'extended_count' => 'INT NOT NULL DEFAULT 0',
        'open_count' => 'INT NOT NULL DEFAULT 0',
        'first_open_at' => 'INT NULL',
        'last_open_at' => 'INT NULL',
    ];

    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%video_record}}', true);
        foreach (self::COLS as $c => $type) {
            if ($t !== null && !isset($t->columns[$c])) {
                $this->execute("ALTER TABLE {{%video_record}} ADD COLUMN $c $type");
            }
        }
        if ($t !== null) {
            $idx = $this->db->createCommand("SHOW INDEX FROM {{%video_record}} WHERE Key_name = 'ix-video_record-expires'")->queryAll();
            if ($idx === []) {
                $this->createIndex('ix-video_record-expires', '{{%video_record}}', ['retention_state', 'expires_at']);
            }
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix-video_record-expires', '{{%video_record}}');
        foreach (array_keys(self::COLS) as $c) {
            $this->dropColumn('{{%video_record}}', $c);
        }
    }
}
