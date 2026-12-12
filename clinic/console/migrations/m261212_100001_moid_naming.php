<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Единое имя номера пациента — MOID (12345, BK65432; в МИС филиала хранится уже с приставкой). Данные не меняются:
 *  - patient_mis_card.mis_moid → moid; вычисляемый mis_moid_digits → moid_digits (ссылается на столбец, поэтому пересоздаётся с индексом);
 *  - branch.patient_id_prefix → moid_prefix (приставка нужна только чтобы узнать филиал по MOID);
 *  - настройка patient_id.other_clinic_suffix → moid.external_suffix (значение переносится).
 * branch_moid не трогаем. Повторный запуск безопасен.
 */
class m261212_100001_moid_naming extends Migration
{
    public function safeUp()
    {
        $card = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        if ($card !== null) {
            $indexes = array_column($this->db->createCommand('SHOW INDEX FROM {{%patient_mis_card}}')->queryAll(), 'Key_name');
            if ($card->getColumn('mis_moid_digits') !== null) {
                if (in_array('ix-patient_mis_card-mis_moid_digits', $indexes, true)) {
                    $this->dropIndex('ix-patient_mis_card-mis_moid_digits', '{{%patient_mis_card}}');
                }
                $this->dropColumn('{{%patient_mis_card}}', 'mis_moid_digits');
            }
            if ($card->getColumn('mis_moid') !== null && $card->getColumn('moid') === null) {
                $this->renameColumn('{{%patient_mis_card}}', 'mis_moid', 'moid');
            }
            $card = $this->db->getTableSchema('{{%patient_mis_card}}', true);
            if ($card->getColumn('moid_digits') === null) {
                $this->execute("ALTER TABLE {{%patient_mis_card}} ADD COLUMN `moid_digits` VARCHAR(64) AS (REGEXP_REPLACE(`moid`, '[^0-9]', '')) STORED");
            }
            $indexes = array_column($this->db->createCommand('SHOW INDEX FROM {{%patient_mis_card}}')->queryAll(), 'Key_name');
            if (!in_array('ix-patient_mis_card-moid_digits', $indexes, true)) {
                $this->createIndex('ix-patient_mis_card-moid_digits', '{{%patient_mis_card}}', 'moid_digits');
            }
        }

        $branch = $this->db->getTableSchema('{{%branch}}', true);
        if ($branch !== null && $branch->getColumn('patient_id_prefix') !== null && $branch->getColumn('moid_prefix') === null) {
            $this->renameColumn('{{%branch}}', 'patient_id_prefix', 'moid_prefix');
        }

        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            $old = (new \yii\db\Query())->select('value')->from('{{%setting}}')->where(['name' => 'patient_id.other_clinic_suffix'])->scalar($this->db);
            $has = (new \yii\db\Query())->from('{{%setting}}')->where(['name' => 'moid.external_suffix'])->exists($this->db);
            if ($old !== false && !$has) {
                $this->update('{{%setting}}', ['name' => 'moid.external_suffix'], ['name' => 'patient_id.other_clinic_suffix']);
            } else {
                $this->delete('{{%setting}}', ['name' => 'patient_id.other_clinic_suffix']);
            }
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix-patient_mis_card-moid_digits', '{{%patient_mis_card}}');
        $this->dropColumn('{{%patient_mis_card}}', 'moid_digits');
        $this->renameColumn('{{%patient_mis_card}}', 'moid', 'mis_moid');
        $this->execute("ALTER TABLE {{%patient_mis_card}} ADD COLUMN `mis_moid_digits` VARCHAR(64) AS (REGEXP_REPLACE(`mis_moid`, '[^0-9]', '')) STORED");
        $this->createIndex('ix-patient_mis_card-mis_moid_digits', '{{%patient_mis_card}}', 'mis_moid_digits');
        $this->renameColumn('{{%branch}}', 'moid_prefix', 'patient_id_prefix');
        $this->update('{{%setting}}', ['name' => 'patient_id.other_clinic_suffix'], ['name' => 'moid.external_suffix']);
    }
}
