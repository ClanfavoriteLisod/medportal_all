<?php

use yii\db\Migration;

/**
 * Помощник может быть закреплён за несколькими администраторами: первичный ключ medadmin_assistant — (user_id, admin_user_id).
 * Если таблица уже создана с ключом по одному помощнику — пересоздаётся с сохранением связей. Повторно безопасна.
 */
class m261124_150001_medadmin_assistant_many extends Migration
{
    public function safeUp()
    {
        $t = $this->db->getTableSchema('{{%medadmin_assistant}}', true);
        if ($t === null || count($t->primaryKey) === 2) {
            return;
        }
        $rows = (new \yii\db\Query())->from('{{%medadmin_assistant}}')->all($this->db);
        $this->dropTable('{{%medadmin_assistant}}');
        $this->createTable('{{%medadmin_assistant}}', [
            'user_id' => $this->integer()->notNull(),
            'admin_user_id' => $this->integer()->notNull(),
            'created_at' => $this->integer()->notNull(),
            'PRIMARY KEY(user_id, admin_user_id)',
        ]);
        $this->createIndex('idx_medadmin_assistant_admin', '{{%medadmin_assistant}}', 'admin_user_id');
        foreach ($rows as $r) {
            $this->insert('{{%medadmin_assistant}}', ['user_id' => $r['user_id'], 'admin_user_id' => $r['admin_user_id'], 'created_at' => $r['created_at']]);
        }
    }

    public function safeDown()
    {
        return true;
    }
}
