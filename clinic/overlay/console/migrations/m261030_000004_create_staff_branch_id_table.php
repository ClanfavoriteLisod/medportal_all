<?php

use yii\db\Migration;

/**
 * Идентификаторы сотрудника (того, кто входит в систему) в главной клинике и в каждом филиале (А-21):
 * по ним ответственный администратор из МИС сопоставляется с учётной записью (А-20). Заполняется вручную
 * в Backend или, если получится, автоматически по данным МИС.
 */
class m261030_000004_create_staff_branch_id_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%staff_branch_id}}', [
            'id' => $this->primaryKey(),
            'user_id' => $this->integer()->notNull(),
            'branch_id' => $this->integer()->notNull(),
            'mis_staff_id' => $this->string(64)->notNull(),
        ]);
        $this->createIndex('ux-staff_branch_id-user_branch', '{{%staff_branch_id}}', ['user_id', 'branch_id'], true);
        $this->createIndex('ux-staff_branch_id-branch_mis', '{{%staff_branch_id}}', ['branch_id', 'mis_staff_id'], true);
        $this->addForeignKey('fk-staff_branch_id-user', '{{%staff_branch_id}}', 'user_id', '{{%user}}', 'id', 'CASCADE', 'CASCADE');
        $this->addForeignKey('fk-staff_branch_id-branch', '{{%staff_branch_id}}', 'branch_id', '{{%branch}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown()
    {
        $this->dropTable('{{%staff_branch_id}}');
    }
}
