<?php

use yii\db\Migration;

/**
 * Java и dcm4che из проекта убраны: DICOMDIR создаёт Python (dicomtools dicomdir). Поле «Путь к dcmdir» в настройках PACS и настройка
 * archive.dicomdir удаляются. Повторно безопасна.
 */
class m261112_130001_drop_dcmdir_settings extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($table !== null && isset($table->columns['dcmdir_path'])) {
            $this->dropColumn('{{%pacs_server}}', 'dcmdir_path');
        }
        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            $this->delete('{{%setting}}', ['name' => 'archive.dicomdir']);
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($table !== null && !isset($table->columns['dcmdir_path'])) {
            $this->addColumn('{{%pacs_server}}', 'dcmdir_path', $this->string(255)->notNull()->defaultValue(''));
        }
    }
}
