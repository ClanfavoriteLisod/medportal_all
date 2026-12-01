<?php

use yii\db\Migration;

/**
 * Скачивание и сжатие больше не используют dcm4che (dcmqr, dcm2dcm, JAI ImageIO). Сохранённое значение dcm4che в настройках
 * «Чем скачивать» и «Чем сжимать» удаляется (действует значение по умолчанию: python и автоматически), настройки каталога JAI и памяти JVM
 * удаляются совсем. Повторно безопасна.
 */
class m261111_140006_drop_dcm4che_download_compress_settings extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%setting}}', true) === null) {
            return;
        }
        $this->delete('{{%setting}}', ['name' => 'pacs.engine', 'value' => 'dcm4che']);
        $this->delete('{{%setting}}', ['name' => 'archive.recompress_engine', 'value' => 'dcm4che']);
        $this->delete('{{%setting}}', ['name' => ['archive.jai_dir', 'archive.recompress_heap_mb']]);
    }

    public function safeDown()
    {
        // удалённые значения не восстанавливаются: dcm4che для скачивания и сжатия в проекте больше нет
    }
}
