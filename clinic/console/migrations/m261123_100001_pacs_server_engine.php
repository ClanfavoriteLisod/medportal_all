<?php

use yii\db\Migration;

/**
 * Способ скачивания исследований — у каждого сервера PACS свой (pacs_server.engine: python = C-MOVE, dicomweb = WADO-RS).
 * Прежняя общая настройка pacs.engine переносится во все существующие серверы и удаляется. Повторно безопасна.
 */
class m261123_100001_pacs_server_engine extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($t === null || isset($t->columns['engine'])) {
            return;
        }
        $value = 'python';
        if ($this->db->getTableSchema('{{%setting}}', true) !== null) {
            $v = (new \yii\db\Query())->select('value')->from('{{%setting}}')->where(['name' => 'pacs.engine'])->scalar($this->db);
            $value = $v === 'dicomweb' ? 'dicomweb' : 'python';
            $this->delete('{{%setting}}', ['name' => 'pacs.engine']);
        }
        $this->addColumn('{{%pacs_server}}', 'engine', $this->string(16)->notNull()->defaultValue('python'));
        $this->update('{{%pacs_server}}', ['engine' => $value]);
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($t !== null && isset($t->columns['engine'])) {
            $this->dropColumn('{{%pacs_server}}', 'engine');
        }
    }
}
