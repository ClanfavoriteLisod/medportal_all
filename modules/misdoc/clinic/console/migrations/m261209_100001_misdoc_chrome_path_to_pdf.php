<?php

declare(strict_types=1);

use yii\db\Migration;

/** Путь к Chromium стал общей настройкой основы (pdf.chrome_path, модуль «Система»): переносим значение misdoc.chrome_path, если его задавали. */
class m261209_100001_misdoc_chrome_path_to_pdf extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%setting}}', true) === null) {
            return;
        }
        $old = (new \yii\db\Query())->select('value')->from('{{%setting}}')->where(['name' => 'misdoc.chrome_path'])->scalar($this->db);
        $has = (new \yii\db\Query())->from('{{%setting}}')->where(['name' => 'pdf.chrome_path'])->exists($this->db);
        if ($old !== false && trim((string) $old) !== '' && !$has) {
            $this->insert('{{%setting}}', ['name' => 'pdf.chrome_path', 'value' => (string) $old, 'updated_at' => date('Y-m-d H:i:s')]);
        }
        $this->delete('{{%setting}}', ['name' => 'misdoc.chrome_path']);
    }

    public function safeDown()
    {
        return true;
    }
}
