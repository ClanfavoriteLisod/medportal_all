<?php

use yii\db\Migration;

/**
 * Служебные поля персоны для списка «Пацієнти»: sort_name (ФИО для сортировки), any_deceased и any_test (признаки «в любой карточке»).
 * Раньше список считал их подзапросами к карточкам для каждого пациента, поэтому открывался больше секунды; теперь это обычные
 * столбцы с индексом. Заполняет их импорт МИС при каждой записи карточки (PatientImporter::listFields); здесь — первичное заполнение.
 * Повторный запуск безопасен.
 */
class m261116_100001_patient_list_columns extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t->getColumn('sort_name') === null) {
            $this->execute('ALTER TABLE {{%patient}} ADD COLUMN `sort_name` VARCHAR(255) NULL AFTER `moid`');
        }
        if ($t->getColumn('any_deceased') === null) {
            $this->execute('ALTER TABLE {{%patient}} ADD COLUMN `any_deceased` TINYINT(1) NOT NULL DEFAULT 0 AFTER `sort_name`');
        }
        if ($t->getColumn('any_test') === null) {
            $this->execute('ALTER TABLE {{%patient}} ADD COLUMN `any_test` TINYINT(1) NOT NULL DEFAULT 0 AFTER `any_deceased`');
        }

        // Первичное заполнение: ФИО — из карточки с ИД персоны, затем из главной клиники, затем по номеру подразделения (как Patient::displayCards)
        $this->execute(<<<'SQL'
UPDATE {{%patient}} p SET
  p.sort_name = LEFT((SELECT c.fullname FROM {{%patient_mis_card}} c
                      WHERE c.patient_id = p.id AND c.fullname IS NOT NULL AND c.fullname <> ''
                      ORDER BY (c.mis_moid = p.moid) DESC, (c.branch_id IN (SELECT b.id FROM {{%branch}} b WHERE b.is_main = 1)) DESC, c.branch_id ASC
                      LIMIT 1), 255),
  p.any_deceased = IF(EXISTS (SELECT 1 FROM {{%patient_mis_card}} c WHERE c.patient_id = p.id AND c.alive = 0), 1, 0),
  p.any_test = IF(EXISTS (SELECT 1 FROM {{%patient_mis_card}} c WHERE c.patient_id = p.id AND c.is_test = 1), 1, 0)
WHERE p.merged_into_id IS NULL
SQL);

        $existing = array_column($this->db->createCommand('SHOW INDEX FROM {{%patient}}')->queryAll(), 'Key_name');
        if (!in_array('ix-patient-list', $existing, true)) {
            $this->createIndex('ix-patient-list', '{{%patient}}', ['merged_into_id', 'any_deceased', 'any_test', 'sort_name', 'id']);
        }
    }

    public function safeDown()
    {
        $this->dropIndex('ix-patient-list', '{{%patient}}');
        $this->dropColumn('{{%patient}}', 'any_test');
        $this->dropColumn('{{%patient}}', 'any_deceased');
        $this->dropColumn('{{%patient}}', 'sort_name');
    }
}
