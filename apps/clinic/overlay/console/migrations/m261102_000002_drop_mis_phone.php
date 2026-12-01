<?php

use yii\db\Migration;

/**
 * Убираем лишние столбцы, которые могла создать прежняя версия: выражение телефона у подразделения и признак «телефон
 * введён вручную» у пациента (телефоны из МИС не загружаются), а также mis_connection и mis_driver (подключение к МИС
 * теперь строится из полей подразделения: mis_type, mis_dsn, mis_username, mis_password; имён подключений нет).
 */
class m261102_000002_drop_mis_phone extends Migration
{
    public function safeUp()
    {
        foreach ([['{{%branch}}', 'mis_phone_expr'], ['{{%patient}}', 'phone_locked'], ['{{%branch}}', 'mis_connection'], ['{{%branch}}', 'mis_driver']] as [$table, $column]) {
            $schema = $this->db->getTableSchema($table, true);
            if ($schema !== null && isset($schema->columns[$column])) {
                $this->dropColumn($table, $column);
            }
        }
    }

    public function safeDown()
    {
        // столбцы не возвращаем: функция телефонов из МИС удалена
    }
}
