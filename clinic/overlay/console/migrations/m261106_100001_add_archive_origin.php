<?php

use yii\db\Migration;

/**
 * Происхождение исследования для срока хранения архива (О-5): clinic — сделано в основной клинике, patient — принесено пациентом (Patient ID с суффиксом),
 * branch — исследование филиала (тогда branch_id). У подразделения может быть свой срок хранения архивов (NULL — общая настройка филиалов).
 * Повтор безопасен.
 */
class m261106_100001_add_archive_origin extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $a = $this->db->getTableSchema('{{%study_archive}}', true);
        if ($a !== null) {
            if (!isset($a->columns['origin'])) {
                $this->execute("ALTER TABLE {{%study_archive}} ADD COLUMN origin VARCHAR(12) NOT NULL DEFAULT 'clinic'");
            }
            if (!isset($a->columns['branch_id'])) {
                $this->execute('ALTER TABLE {{%study_archive}} ADD COLUMN branch_id INT NULL');
            }
        }
        $b = $this->db->getTableSchema('{{%branch}}', true);
        if ($b !== null && !isset($b->columns['archive_retention_days'])) {
            $this->execute('ALTER TABLE {{%branch}} ADD COLUMN archive_retention_days INT NULL');
        }
    }

    public function safeDown()
    {
        $this->execute('ALTER TABLE {{%branch}} DROP COLUMN archive_retention_days');
        $this->execute('ALTER TABLE {{%study_archive}} DROP COLUMN branch_id');
        $this->execute('ALTER TABLE {{%study_archive}} DROP COLUMN origin');
    }
}
