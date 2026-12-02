<?php

use yii\db\Migration;

/**
 * Персона (patient) — только объект-связка и первичный ИД. Всё, что приходит из МИС (ФИО, дата рождения, пол, ответственный
 * администратор, признаки умершего/тестового), живёт в карточках patient_mis_card. Перед удалением столбцов значения копируются
 * в карточки (где у карточки пусто). У карточки появляется synced_at: пуст — карточка ещё не перечитана из МИС
 * (`mis/import <ИД> --full` заполнит). Повторный запуск безопасен.
 */
class m261113_160001_patient_service_only extends Migration
{
    private const DROP = ['fullname', 'dob', 'sex', 'phone', 'mis_admin_staff_id', 'mis_admin_branch_id', 'admin_user_id', 'admin_locked', 'is_deceased', 'is_test'];

    public function safeUp()
    {
        $card = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        if ($card->getColumn('synced_at') === null) {
            $this->addColumn('{{%patient_mis_card}}', 'synced_at', $this->integer()->null());
        }

        $patient = $this->db->getTableSchema('{{%patient}}', true);
        foreach (['fullname', 'dob', 'sex'] as $name) {
            if ($patient->getColumn($name) !== null && $card->getColumn($name) !== null) {
                $empty = $name === 'dob' ? "c.`dob` IS NULL" : "c.`$name` IS NULL OR c.`$name` = ''"; // для даты сравнение с '' в строгом режиме — ошибка
                $this->execute("UPDATE {{%patient_mis_card}} c INNER JOIN {{%patient}} p ON p.id = c.patient_id SET c.`$name` = p.`$name` WHERE $empty");
            }
        }
        foreach ($patient->foreignKeys as $fkName => $fk) {
            if (isset($fk['admin_user_id'])) {
                $this->dropForeignKey($fkName, '{{%patient}}');
            }
        }
        foreach (self::DROP as $name) {
            if ($patient->getColumn($name) !== null) {
                $this->dropColumn('{{%patient}}', $name); // индексы по одному столбцу удаляются вместе с ним
            }
        }
    }

    public function safeDown()
    {
        echo "m261113_160001_patient_service_only: откат не поддерживается.\n";

        return false;
    }
}
