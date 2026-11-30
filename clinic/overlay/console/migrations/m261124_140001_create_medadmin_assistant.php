<?php

use yii\db\Migration;

/**
 * medadmin_assistant — «помощник администратора» закреплён за личным мед.администратором: видит его пациентов («Мои») и получает его уведомления.
 * У помощника один администратор (user_id уникален), у администратора может быть несколько помощников. Повторно безопасна.
 */
class m261124_140001_create_medadmin_assistant extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%medadmin_assistant}}', true) !== null) {
            return;
        }
        $this->createTable('{{%medadmin_assistant}}', [
            'user_id' => $this->integer()->notNull(), // помощник
            'admin_user_id' => $this->integer()->notNull(), // личный мед.администратор
            'created_at' => $this->integer()->notNull(),
            'PRIMARY KEY(user_id, admin_user_id)',
        ]);
        $this->createIndex('idx_medadmin_assistant_admin', '{{%medadmin_assistant}}', 'admin_user_id');
    }

    public function safeDown()
    {
        $this->dropTable('{{%medadmin_assistant}}');
    }
}
