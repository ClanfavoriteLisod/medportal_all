<?php

use yii\db\Migration;

/**
 * Сколько карточек в МИС подразделения (mis_total) и когда это посчитано (mis_total_at): для сравнения с числом карточек в базе клиники
 * на странице «Воркеры». Повторно безопасна.
 */
class m261111_110003_add_mis_total_to_state extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%mis_import_state}}', true);
        if (!isset($table->columns['mis_total'])) {
            $this->addColumn('{{%mis_import_state}}', 'mis_total', $this->bigInteger()->null());
        }
        if (!isset($table->columns['mis_total_at'])) {
            $this->addColumn('{{%mis_import_state}}', 'mis_total_at', $this->integer()->null());
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%mis_import_state}}', 'mis_total_at');
        $this->dropColumn('{{%mis_import_state}}', 'mis_total');
    }
}
