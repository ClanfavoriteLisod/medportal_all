<?php

use yii\db\Migration;

/**
 * Обработка видео процедур воркерами (spec/MODULES.md, 7.4): попытки и пауза до повтора, ход копирования/выгрузки, отметка «удалённая запись
 * убрана из облака». Назначение хранилища «Видео процедур» (`video`): если не задано — то же хранилище, что у документов (поменять — backend → Хранилища).
 */
class m261203_500002_video_processing extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%video_record}}', true);
        if ($t !== null) {
            foreach ([
                'attempts' => $this->integer()->notNull()->defaultValue(0),
                'retry_after' => $this->integer()->null(),
                'progress' => $this->smallInteger()->null(),
                'purged_at' => $this->integer()->null(),
            ] as $col => $type) {
                if ($t->getColumn($col) === null) {
                    $this->addColumn('{{%video_record}}', $col, $type);
                }
            }
        }
        if ($this->db->getTableSchema('{{%storage_assignment}}', true) !== null) {
            $has = (new \yii\db\Query())->from('{{%storage_assignment}}')->where(['purpose' => 'video'])->exists($this->db);
            $doc = (new \yii\db\Query())->from('{{%storage_assignment}}')->where(['purpose' => 'document'])->orderBy(['id' => SORT_ASC])->one($this->db);
            if (!$has && $doc) {
                $this->insert('{{%storage_assignment}}', ['purpose' => 'video', 'profile_id' => $doc['profile_id'], 'access_id' => null, 'updated_at' => time(), 'updated_by' => null]);
            }
        }

        return true;
    }

    public function safeDown()
    {
        foreach (['attempts', 'retry_after', 'progress', 'purged_at'] as $col) {
            $this->dropColumn('{{%video_record}}', $col);
        }

        return true;
    }
}
