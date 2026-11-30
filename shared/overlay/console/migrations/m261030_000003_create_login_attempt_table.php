<?php

use yii\db\Migration;

/**
 * Неудачные попытки входа сотрудников (Б-2): по ним common\components\security\LoginThrottle блокирует вход
 * после серии ошибок. Записи старше суток чистятся при каждой новой неудаче.
 */
class m261030_000003_create_login_attempt_table extends Migration
{
    public function safeUp()
    {
        $this->createTable('{{%login_attempt}}', [
            'id' => $this->primaryKey(),
            'username' => $this->string(128)->notNull(),
            'ip' => $this->string(45)->null(),
            'created_at' => $this->dateTime()->notNull(),
        ]);
        $this->createIndex('idx-login_attempt-username', '{{%login_attempt}}', ['username', 'created_at']);
        $this->createIndex('idx-login_attempt-ip', '{{%login_attempt}}', ['ip', 'created_at']);
    }

    public function safeDown()
    {
        $this->dropTable('{{%login_attempt}}');
    }
}
