<?php

declare(strict_types=1);

use yii\db\Migration;

/**
 * Единое имя номера пациента — MOID (12345, BK65432; в МИС филиала хранится уже с приставкой). Данные не меняются:
 *  - patient_mis_card.mis_moid → moid; вычисляемый mis_moid_digits → moid_digits (ссылается на столбец, поэтому пересоздаётся с индексом);
 *  - branch.patient_id_prefix → moid_prefix (приставка нужна только чтобы узнать филиал по MOID);
 *  - суффикс исследований других клиник (был общей настройкой patient_id.other_clinic_suffix, «-P») → поле подразделения
 *    branch.moid_external_suffix (подключение к МИС): значение получает главная клиника, у филиалов пусто; настройка удаляется.
 *  - branch.archive_retention_days удаляется: подразделение (подключение к МИС) не знает о сроках хранения, они только в модуле хранения
 *    (storage.retention_branch_*; как считать исследования под MOID филиала — storage.retention_branch_origin).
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
        if ($branch !== null && $branch->getColumn('moid_external_suffix') === null) {
            $this->addColumn('{{%branch}}', 'moid_external_suffix', $this->string(16)->notNull()->defaultValue('')->after('moid_prefix'));
            $suffix = '-P'; // прежнее значение по умолчанию
            if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
                $old = (new \yii\db\Query())->select('value')->from('{{%setting}}')->where(['name' => ['patient_id.other_clinic_suffix', 'moid.external_suffix']])->scalar($this->db);
                $suffix = $old !== false && $old !== null ? trim((string) $old) : $suffix;
            }
            $this->update('{{%branch}}', ['moid_external_suffix' => $suffix], ['is_main' => 1]);
        }
        if ($branch !== null && $branch->getColumn('archive_retention_days') !== null) {
            $this->dropColumn('{{%branch}}', 'archive_retention_days');
        }
        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            $this->delete('{{%setting}}', ['name' => ['patient_id.other_clinic_suffix', 'moid.external_suffix']]);
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix-patient_mis_card-moid_digits', '{{%patient_mis_card}}');
        $this->dropColumn('{{%patient_mis_card}}', 'moid_digits');
        $this->renameColumn('{{%patient_mis_card}}', 'moid', 'mis_moid');
        $this->execute("ALTER TABLE {{%patient_mis_card}} ADD COLUMN `mis_moid_digits` VARCHAR(64) AS (REGEXP_REPLACE(`mis_moid`, '[^0-9]', '')) STORED");
        $this->createIndex('ix-patient_mis_card-mis_moid_digits', '{{%patient_mis_card}}', 'mis_moid_digits');
        $this->addColumn('{{%branch}}', 'archive_retention_days', $this->integer()->null());
        $this->dropColumn('{{%branch}}', 'moid_external_suffix');
        $this->renameColumn('{{%branch}}', 'moid_prefix', 'patient_id_prefix');
    }
}
