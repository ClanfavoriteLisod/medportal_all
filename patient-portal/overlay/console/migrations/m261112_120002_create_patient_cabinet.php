<?php

use yii\db\Migration;

/**
 * Кабинет пациента на портале — отдельная таблица (patient_cabinet): телефон (необязательный; если есть, он же логин), хеш пароля,
 * хеш ссылки для входа, признаки входа и состояние. Профиль пациента (ФИО, дата рождения, контакт администратора) остаётся в patient.
 * Связь 1:1 (patient_id уникален); телефон НЕ уникален: один номер может быть у нескольких пациентов (семья), подходит тот, чей пароль верен.
 * Данные, лежавшие в patient (телефон, пароль, ссылка), переносятся в кабинет и из patient удаляются. Повторно безопасна.
 */
class m261112_120002_create_patient_cabinet extends Migration
{
    private const OLD = ['phone', 'password_hash', 'must_change_password', 'password_changed_at', 'last_login_at', 'link_key_hash', 'link_issued_at', 'link_last_used_at', 'access_epoch'];

    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        if ($this->db->getTableSchema('{{%patient_cabinet}}', true) === null) {
            $this->createTable('{{%patient_cabinet}}', [
                'id' => $this->primaryKey(),
                'patient_id' => $this->integer()->notNull(),
                'phone' => $this->string(20)->null(),
                'status' => $this->string(8)->notNull()->defaultValue('active'), // active | blocked
                'password_hash' => $this->string(255)->null(),
                'must_change_password' => $this->boolean()->notNull()->defaultValue(1),
                'password_changed_at' => $this->integer()->null(),
                'link_key_hash' => $this->char(64)->null(),
                'link_issued_at' => $this->integer()->null(),
                'link_last_used_at' => $this->integer()->null(),
                'access_epoch' => $this->integer()->notNull()->defaultValue(0),
                'last_login_at' => $this->integer()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->createIndex('ux-patient_cabinet-patient', '{{%patient_cabinet}}', 'patient_id', true);
            $this->createIndex('ix-patient_cabinet-phone', '{{%patient_cabinet}}', 'phone');
            $this->createIndex('ux-patient_cabinet-link_key_hash', '{{%patient_cabinet}}', 'link_key_hash', true);
            $this->addForeignKey('fk-patient_cabinet-patient', '{{%patient_cabinet}}', 'patient_id', '{{%patient}}', 'id', 'CASCADE', 'CASCADE');
        }

        $t = $this->db->getTableSchema('{{%patient}}', true);
        if ($t === null) {
            return;
        }
        $has = static fn (string $c): bool => isset($t->columns[$c]);
        if ($has('phone') || $has('password_hash') || $has('link_key_hash')) {
            $col = static fn (string $c, string $default): string => $has($c) ? 'p.' . $c : $default;
            $where = array_filter([$has('phone') ? 'p.phone IS NOT NULL' : null, $has('password_hash') ? 'p.password_hash IS NOT NULL' : null, $has('link_key_hash') ? 'p.link_key_hash IS NOT NULL' : null]);
            $this->execute(
                'INSERT IGNORE INTO {{%patient_cabinet}} (patient_id, phone, status, password_hash, must_change_password, password_changed_at, link_key_hash, link_issued_at, link_last_used_at, access_epoch, last_login_at, created_at, updated_at) '
                . 'SELECT p.id, ' . $col('phone', 'NULL') . ", 'active', " . $col('password_hash', 'NULL') . ', ' . $col('must_change_password', '1') . ', ' . $col('password_changed_at', 'NULL') . ', '
                . $col('link_key_hash', 'NULL') . ', ' . $col('link_issued_at', 'NULL') . ', ' . $col('link_last_used_at', 'NULL') . ', ' . $col('access_epoch', '0') . ', ' . $col('last_login_at', 'NULL')
                . ', UNIX_TIMESTAMP(), UNIX_TIMESTAMP() FROM {{%patient}} p WHERE ' . implode(' OR ', $where)
            );
        }
        // данные уже в кабинете: дубликатов (особенно хешей) в patient не оставляем
        foreach (self::OLD as $c) {
            if ($has($c)) {
                $this->dropColumn('{{%patient}}', $c);
            }
        }
    }

    public function safeDown()
    {
        $this->dropTable('{{%patient_cabinet}}');
    }
}
