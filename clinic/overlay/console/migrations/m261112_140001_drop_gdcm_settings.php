<?php

use yii\db\Migration;

/**
 * GDCM из проекта убран: сжатие снимков делает только Python (dicomtools). Удаляются настройки archive.recompress_engine и
 * archive.gdcm_dir; формат jpeg_lossless (его умел только GDCM) заменяется выключенным сжатием. Повторно безопасна.
 */
class m261112_140001_drop_gdcm_settings extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%setting}}', true) === null) {
            return;
        }
        $this->delete('{{%setting}}', ['name' => ['archive.recompress_engine', 'archive.gdcm_dir']]);
        $this->update('{{%setting}}', ['value' => 'off'], ['name' => 'archive.recompress', 'value' => 'jpeg_lossless']);
    }

    public function safeDown()
    {
    }
}
