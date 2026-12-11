<?php

use yii\db\Migration;

/**
 * Очередь SMS ведёт клиника, на портале таблица sms_message не нужна: убираем её, если она осталась от прежней версии (и пуста).
 */
class m261119_200001_drop_sms_message extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%sms_message}}', true) === null) {
            return;
        }
        if ((int) (new \yii\db\Query())->from('{{%sms_message}}')->count('*', $this->db) > 0) {
            return; // там что-то есть — не трогаем, пусть решит человек
        }
        $this->dropTable('{{%sms_message}}');
    }

    public function safeDown()
    {
        return true;
    }
}
