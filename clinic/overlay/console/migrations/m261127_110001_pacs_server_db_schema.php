<?php

use yii\db\Migration;

/**
 * Версия PACS у каждого сервера (pacs_server.db_schema): '2' — dcm4chee 2.x, '5' — dcm4chee-arc 5.x. От неё зависит, как читается база PACS.
 * Существующие серверы остаются на '2'. Повторно безопасна.
 */
class m261127_110001_pacs_server_db_schema extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($t === null || isset($t->columns['db_schema'])) {
            return;
        }
        $this->addColumn('{{%pacs_server}}', 'db_schema', $this->string(4)->notNull()->defaultValue('2'));
    }

    public function safeDown()
    {
        $t = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($t !== null && isset($t->columns['db_schema'])) {
            $this->dropColumn('{{%pacs_server}}', 'db_schema');
        }
    }
}
