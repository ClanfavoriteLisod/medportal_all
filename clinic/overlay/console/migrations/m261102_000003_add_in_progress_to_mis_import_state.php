<?php

use yii\db\Migration;

/**
 * Признак «предыдущий проход остановился до конца данных» (по времени, лимиту или ошибке). Пока он стоит, следующий запуск
 * продолжает ТОЧНО с сохранённой позиции (дата + ключ); запас назад (mis.import_overlap_sec) применяется только после
 * прохода, дочитавшего до конца. Иначе большой блок записей с одной датой изменения перечитывался бы с начала на каждом
 * запуске и никогда не заканчивался.
 */
class m261102_000003_add_in_progress_to_mis_import_state extends Migration
{
    public function safeUp()
    {
        $table = $this->db->getTableSchema('{{%mis_import_state}}', true);
        if (!isset($table->columns['in_progress'])) {
            $this->addColumn('{{%mis_import_state}}', 'in_progress', $this->boolean()->notNull()->defaultValue(0));
        }
        // прежняя версия сохраняла позицию, не различая причину остановки: частичные и аварийные проходы продолжаем с неё
        $this->update('{{%mis_import_state}}', ['in_progress' => 1], ['last_status' => ['partial', 'error']]);
    }

    public function safeDown()
    {
        $this->dropColumn('{{%mis_import_state}}', 'in_progress');
    }
}
