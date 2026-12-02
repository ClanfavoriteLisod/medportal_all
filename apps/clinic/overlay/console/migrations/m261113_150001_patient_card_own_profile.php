<?php

use yii\db\Migration;

/**
 * Карточка МИС получает собственные данные профиля (ФИО, дата рождения, пол, адрес, e-mail, ответственный врач): в каждом
 * подразделении они свои. В `patient` остаются ФИО/дата рождения/пол как «лицо» персоны (берутся из первичной карточки) и
 * технические поля. Поле linked_moid карточки переименовано в branch_moid (как в МИС: есть — карточка не первичная).
 * Повторный запуск безопасен.
 */
class m261113_150001_patient_card_own_profile extends Migration
{
    private const MOVED = ['sex' => 'char(1)', 'country' => 'string(128)', 'city' => 'string(128)', 'county' => 'string(128)',
        'email' => 'string(255)', 'provider_ref' => 'string(128)'];

    public function safeUp()
    {
        $card = $this->db->getTableSchema('{{%patient_mis_card}}', true);
        if ($card->getColumn('linked_moid') !== null && $card->getColumn('branch_moid') === null) {
            $this->renameColumn('{{%patient_mis_card}}', 'linked_moid', 'branch_moid');
        }
        if ($card->getColumn('fullname') === null) {
            $this->addColumn('{{%patient_mis_card}}', 'fullname', $this->string(255)->null());
        }
        if ($card->getColumn('dob') === null) {
            $this->addColumn('{{%patient_mis_card}}', 'dob', $this->date()->null());
        }
        foreach (self::MOVED as $name => $type) {
            if ($card->getColumn($name) === null) {
                $this->addColumn('{{%patient_mis_card}}', $name, $type === 'char(1)' ? $this->char(1)->null() : $this->string((int) filter_var($type, FILTER_SANITIZE_NUMBER_INT))->null());
            }
        }

        // перенос прежнего общего профиля персоны в её карточки, пока они не перечитаны из МИС
        $patient = $this->db->getTableSchema('{{%patient}}', true);
        $have = array_values(array_filter(array_merge(['dob'], array_keys(self::MOVED)), static function ($n) use ($patient) {
            return $patient->getColumn($n) !== null;
        }));
        if ($have !== []) {
            $set = implode(', ', array_map(static function ($n) {
                return "c.`$n` = p.`$n`";
            }, $have));
            $this->execute("UPDATE {{%patient_mis_card}} c INNER JOIN {{%patient}} p ON p.id = c.patient_id SET $set");
        }
        foreach (['country', 'city', 'county', 'email', 'provider_ref', 'profile_branch_id'] as $name) { // dob и sex остаются в patient как «лицо» персоны
            if ($patient->getColumn($name) !== null) {
                if ($name === 'profile_branch_id') {
                    $this->dropForeignKeysOf('{{%patient}}', $name);
                }
                $this->dropColumn('{{%patient}}', $name);
            }
        }
    }

    private function dropForeignKeysOf(string $table, string $column): void
    {
        foreach ($this->db->getSchema()->getTableSchema($table, true)->foreignKeys as $fkName => $fk) {
            if (isset($fk[$column])) {
                $this->dropForeignKey($fkName, $table);
            }
        }
    }

    public function safeDown()
    {
        echo "m261113_150001_patient_card_own_profile: откат не поддерживается.\n";

        return false;
    }
}
