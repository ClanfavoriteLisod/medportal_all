<?php

use yii\db\Migration;

/**
 * Рабочее место больше не выбирает разделы меню и вкладки карточки: что видно, решают права групп доступа места
 * (раньше то же настраивалось в двух местах). Удаляет столбцы `sections`, `blocks`, если они есть (dev с первой версией таблицы).
 */
class m261203_200003_workplace_drop_sections extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%workplace}}', true);
        if ($t === null) {
            return true;
        }
        foreach (['sections', 'blocks'] as $col) {
            if ($t->getColumn($col) !== null) {
                $this->dropColumn('{{%workplace}}', $col);
            }
        }

        return true;
    }

    public function safeDown()
    {
        return true;
    }
}
