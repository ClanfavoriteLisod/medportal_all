<?php

use yii\db\Migration;

/**
 * Каталог дистрибутива eFilmLite (программа просмотра в архиве исследования, ТЗ Ар-1): пусто — third-party/eFilmLite в проекте.
 */
class m261102_000010_add_efilm_dir_to_pacs_server extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120'); // чужая открытая транзакция не должна вешать миграцию навсегда
        $schema = $this->db->getTableSchema('{{%pacs_server}}', true);
        if ($schema !== null && !isset($schema->columns['efilm_dir'])) {
            $this->addColumn('{{%pacs_server}}', 'efilm_dir', $this->string(255)->notNull()->defaultValue(''));
        }
    }

    public function safeDown()
    {
        $this->dropColumn('{{%pacs_server}}', 'efilm_dir');
    }
}
