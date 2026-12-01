<?php

use yii\db\Migration;

/**
 * Состояние импорта из МИС по подразделениям: до какой записи дочитано (водяной знак), когда был запуск, чем закончился.
 * Заменяет выбор «времени последнего успешного запуска по журналу» прежней системы: водяной знак — дата изменения
 * последней прочитанной записи, поэтому расхождение часов серверов ничего не теряет.
 */
class m261031_000003_create_mis_import_state_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%mis_import_state}}', [
            'branch_id' => $this->integer()->notNull(),
            'cursor_dlc' => $this->string(32)->null(),
            'cursor_id' => $this->string(64)->null(),
            'last_run_at' => $this->integer()->null(),
            'last_ok_at' => $this->integer()->null(),
            'last_status' => $this->string(16)->null(), // ok | partial | error
            'last_error' => $this->text()->null(),
            'last_processed' => $this->integer()->notNull()->defaultValue(0),
            'total_processed' => $this->bigInteger()->notNull()->defaultValue(0),
            'PRIMARY KEY(branch_id)',
        ]);
        $this->addForeignKey('fk-mis_import_state-branch', '{{%mis_import_state}}', 'branch_id', '{{%branch}}', 'id', 'CASCADE', 'CASCADE');
    }

    public function safeDown()
    {
        $this->dropTable('{{%mis_import_state}}');
    }
}
