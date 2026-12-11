<?php

use yii\db\Migration;

/**
 * Инструменты dcm4che и каталог скачивания — внутри проекта: пустое значение пути к dcmqr означает встроенный
 * third-party/dcm4che-2.0.29/bin/dcmqr, пустой каталог скачивания — runtime/pacs-download (относительные пути считаются от корня проекта).
 */
class m261102_000009_pacs_paths_in_project extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120'); // чужая открытая транзакция не должна вешать миграцию навсегда
        $schema = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($schema === null) {
            return;
        }
        if (isset($schema->columns['dcmqr_path'])) {
            $this->alterColumn('{{%pacs_server}}', 'dcmqr_path', $this->string(255)->notNull()->defaultValue(''));
            $this->update('{{%pacs_server}}', ['dcmqr_path' => ''], ['dcmqr_path' => 'dcmqr']);
        }
        if (isset($schema->columns['spool_dir'])) {
            $this->alterColumn('{{%pacs_server}}', 'spool_dir', $this->string(255)->notNull()->defaultValue(''));
            $this->update('{{%pacs_server}}', ['spool_dir' => ''], ['spool_dir' => '/var/spool/clinic-dicom']);
        }
    }

    public function safeDown()
    {
        return true; // прежние значения по умолчанию не восстанавливаем: пустое значение остаётся допустимым
    }
}
