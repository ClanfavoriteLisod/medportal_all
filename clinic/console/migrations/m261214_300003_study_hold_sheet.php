<?php

use yii\db\Migration;

/** Итог последнего чтения таблицы врачей (модуль study_hold, spec/STUDY-HOLD.md): одна строка. */
class m261214_300003_study_hold_sheet extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%study_hold_sheet}}', true) === null) {
            $this->createTable('{{%study_hold_sheet}}', [
                'id' => $this->primaryKey(),
                'read_at' => $this->integer()->null(),
                'ok' => $this->tinyInteger()->notNull()->defaultValue(0),
                'error' => $this->text()->null(),
                'rows' => $this->integer()->null(),
            ], $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%study_hold_sheet}}');
    }
}
