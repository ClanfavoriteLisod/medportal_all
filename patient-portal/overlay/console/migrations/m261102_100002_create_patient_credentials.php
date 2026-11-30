<?php

use yii\db\Migration;

/**
 * Вход пациента на портал (ТЗ П-1): хеш пароля (его присылает клиника, сам пароль на портал не передаётся), признак «сменить при первом входе»,
 * журнал неудачных попыток входа (защита от подбора).
 */
class m261102_100002_create_patient_credentials extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $t = $this->db->getTableSchema('{{%patient}}', true);
        $add = function (string $name, $type) use ($t) {
            if ($t !== null && !isset($t->columns[$name])) {
                $this->addColumn('{{%patient}}', $name, $type);
            }
        };
        $add('password_hash', $this->string(255)->null());
        $add('must_change_password', $this->boolean()->notNull()->defaultValue(1));
        $add('password_changed_at', $this->integer()->null());
        $add('last_login_at', $this->integer()->null());

        if ($this->db->getTableSchema('{{%patient_login_attempt}}', true) === null) {
            $this->createTable('{{%patient_login_attempt}}', [
                'id' => $this->primaryKey(),
                'phone' => $this->string(20)->notNull(),
                'ip' => $this->string(45)->notNull(),
                'created_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ix-patient_login_attempt-phone', '{{%patient_login_attempt}}', ['phone', 'created_at']);
            $this->createIndex('ix-patient_login_attempt-ip', '{{%patient_login_attempt}}', ['ip', 'created_at']);
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_login_attempt}}');
        foreach (['last_login_at', 'password_changed_at', 'must_change_password', 'password_hash'] as $c) {
            $this->dropColumn('{{%patient}}', $c);
        }
    }
}
