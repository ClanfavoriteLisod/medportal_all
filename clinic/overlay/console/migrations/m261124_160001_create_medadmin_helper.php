<?php

use yii\db\Migration;

/**
 * medadmin_helper — отметка «помощник администратора» у учётки группы medadmin (ставится вручную, как «личная учётка»). Закрепление помощников
 * за администраторами — в medadmin_assistant. Уже закреплённые помощники помечаются. Повторно безопасна.
 */
class m261124_160001_create_medadmin_helper extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%medadmin_helper}}', true) !== null) {
            return;
        }
        $this->createTable('{{%medadmin_helper}}', [
            'user_id' => $this->integer()->notNull(),
            'created_at' => $this->integer()->notNull(),
            'PRIMARY KEY(user_id)',
        ]);
        if ($this->db->getTableSchema('{{%medadmin_assistant}}', true) !== null) {
            foreach ((new \yii\db\Query())->select('user_id')->distinct()->from('{{%medadmin_assistant}}')->column($this->db) as $id) {
                $this->insert('{{%medadmin_helper}}', ['user_id' => (int) $id, 'created_at' => time()]);
            }
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%medadmin_helper}}');
    }
}
