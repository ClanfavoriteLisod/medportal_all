<?php

use yii\db\Migration;

/**
 * Подразделение хранит всё для импорта из МИС само (в БД, а не в файлах конфигурации): тип МИС, строку подключения,
 * пользователя и зашифрованный пароль, кодировку, включён ли импорт. Подразделений может быть много,
 * добавляются и меняются в backend. Миграция безопасна для БД, где таблица уже создана прежней версией.
 */
class m261102_000001_extend_branch_for_mis extends Migration
{
    public function safeUp()
    {
        $table = $this->db->getTableSchema('{{%branch}}', true);
        $add = function (string $name, $type) use ($table) {
            if (!isset($table->columns[$name])) {
                $this->addColumn('{{%branch}}', $name, $type);
            }
        };
        $add('mis_type', $this->string(16)->notNull()->defaultValue('none')); // none | doctoreleks | aria (до 2026-12-08 — doctorelex)
        $add('mis_dsn', $this->string(255)->null());
        $add('mis_username', $this->string(128)->null());
        $add('mis_password', $this->text()->null()); // зашифровано (SecretBox), в открытом виде не хранится
        $add('mis_charset', $this->string(32)->notNull()->defaultValue('none'));
        $add('import_enabled', $this->boolean()->notNull()->defaultValue(1));

        // прежний столбец mis_driver (mssql | sybase) больше не обязателен
        $this->alterColumn('{{%branch}}', 'mis_driver', $this->string(16)->notNull()->defaultValue(''));
        $this->update('{{%branch}}', ['mis_type' => 'doctoreleks'], ['mis_type' => 'none', 'mis_driver' => 'mssql']);
        $this->update('{{%branch}}', ['mis_type' => 'aria', 'mis_charset' => 'cp1252_as_cp1251'], ['mis_type' => 'none', 'mis_driver' => 'sybase']);
    }

    public function safeDown()
    {
        foreach (['mis_type', 'mis_dsn', 'mis_username', 'mis_password', 'mis_charset', 'import_enabled'] as $column) {
            $this->dropColumn('{{%branch}}', $column);
        }
    }
}
