<?php

use yii\db\Migration;

/**
 * medadmin_personal — пометка «личная учётка» у мед.администраторов: в списке «Администратор» фильтра пациентов только они.
 * Уже существующим мед.администраторам пометка ставится сразу (список не опустеет); общие снимаются в Backend → Система →
 * «Личные мед.администраторы». Повторно безопасна.
 */
class m261120_150001_create_medadmin_personal extends Migration
{
    public function safeUp()
    {
        if ($this->db->getTableSchema('{{%medadmin_personal}}', true) !== null) {
            return;
        }
        $this->createTable('{{%medadmin_personal}}', [
            'user_id' => $this->integer()->notNull(),
            'created_at' => $this->integer()->notNull(),
            'PRIMARY KEY(user_id)',
        ]);
        $this->execute(
            'INSERT INTO {{%medadmin_personal}} (user_id, created_at)
             SELECT CAST(a.user_id AS UNSIGNED), UNIX_TIMESTAMP() FROM {{%auth_assignment}} a WHERE a.item_name = \'medadmin\''
        );
    }

    public function safeDown()
    {
        $this->dropTable('{{%medadmin_personal}}');
    }
}
