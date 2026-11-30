<?php

use yii\db\Migration;

/**
 * Скачивание и сжатие больше не используют dcmqr и dcm2dcm (Python dicomtools, GDCM), из dcm4che остался только dcmdir (DICOMDIR).
 * Поэтому путь настраивается к dcmdir: новое поле dcmdir_path; значение переносится из dcmqr_path (…/dcmqr → …/dcmdir). Старое поле остаётся без использования.
 * Повторно безопасна.
 */
class m261111_130005_pacs_server_dcmdir_path extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $table = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($table === null) {
            return;
        }
        if (!isset($table->columns['dcmdir_path'])) {
            $this->addColumn('{{%pacs_server}}', 'dcmdir_path', $this->string(255)->notNull()->defaultValue(''));
        }
        if (isset($table->columns['dcmqr_path'])) {
            foreach ((new \yii\db\Query())->select(['id', 'dcmqr_path'])->from('{{%pacs_server}}')->where(['dcmdir_path' => ''])->andWhere(['<>', 'dcmqr_path', ''])->all($this->db) as $row) {
                $path = (string) $row['dcmqr_path'];
                $dir = rtrim($path, '/');
                // указан либо сам dcmqr, либо каталог bin: dcmdir лежит рядом
                $new = str_ends_with($dir, '/dcmqr') ? substr($dir, 0, -5) . 'dcmdir' : (str_ends_with($dir, 'dcmqr') ? 'dcmdir' : $dir . '/dcmdir');
                $this->update('{{%pacs_server}}', ['dcmdir_path' => $new], ['id' => $row['id']]);
            }
        }
    }

    public function safeDown()
    {
        $table = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($table !== null && isset($table->columns['dcmdir_path'])) {
            $this->dropColumn('{{%pacs_server}}', 'dcmdir_path');
        }
    }
}
