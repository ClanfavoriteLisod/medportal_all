<?php

use yii\db\Migration;

/**
 * Связь из архивной МИС (spec/MIS-ARCHIVE.md, 2026-12-18): у карточки старой МИС — с какой карточкой она была связана там. Только для показа:
 * на связи и объединения персон не влияет. Заполняется повторным «Связать с архивом». Повторный запуск безопасен.
 */
class m261218_900001_patient_mis_card_archive_link extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        if ($t !== null && !isset($t->columns['archive_link'])) {
            $this->addColumn('{{%patient_mis_card}}', 'archive_link', $this->string(64)->null()->comment('архивная МИС: связь в старой МИС (MOID), только показ'));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%patient_mis_card}}', 'archive_link');
    }
}
