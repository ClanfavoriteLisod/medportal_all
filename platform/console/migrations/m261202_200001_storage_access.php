<?php

use yii\db\Migration;

/**
 * Хранилища: ключи — в доступы (storage_access), назначения — в storage_assignment (backend → Хранилища).
 * Ключ и секрет хранилища переносятся в доступ «Основной» (режим «запись»; секрет — как есть, зашифрованным) и становятся основным доступом
 * (storage_profile.access_id). Назначения приложения раскладывает его миграция (следом), прежний признак is_active убирает m261202_200003.
 */
class m261202_200001_storage_access extends Migration
{
    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');
        $p = $this->db->getTableSchema('{{%storage_profile}}', true);
        if ($p === null) {
            return;
        }
        if ($this->db->getTableSchema('{{%storage_access}}', true) === null) {
            $this->createTable('{{%storage_access}}', [
                'id' => $this->primaryKey(),
                'profile_id' => $this->integer()->notNull(),
                'name' => $this->string(120)->notNull(),
                'mode' => $this->string(8)->notNull()->defaultValue('write'), // read | write
                'access_key' => $this->string(128)->null(),
                'secret' => $this->text()->null(), // зашифровано SecretBox
                'note' => $this->string(255)->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ]);
            $this->addForeignKey('fk-storage_access-profile', '{{%storage_access}}', 'profile_id', '{{%storage_profile}}', 'id', 'CASCADE', 'CASCADE');
        }
        if ($this->db->getTableSchema('{{%storage_assignment}}', true) === null) {
            $this->createTable('{{%storage_assignment}}', [
                'id' => $this->primaryKey(),
                'purpose' => $this->string(32)->notNull(),
                'profile_id' => $this->integer()->notNull(),
                'access_id' => $this->integer()->null(),
                'updated_at' => $this->integer()->notNull(),
                'updated_by' => $this->integer()->null(),
            ]);
            $this->createIndex('ux-storage_assignment-purpose-profile', '{{%storage_assignment}}', ['purpose', 'profile_id'], true);
            $this->addForeignKey('fk-storage_assignment-profile', '{{%storage_assignment}}', 'profile_id', '{{%storage_profile}}', 'id', 'CASCADE', 'CASCADE');
            $this->addForeignKey('fk-storage_assignment-access', '{{%storage_assignment}}', 'access_id', '{{%storage_access}}', 'id', 'SET NULL', 'CASCADE');
        }
        if (!isset($p->columns['access_id'])) {
            $this->addColumn('{{%storage_profile}}', 'access_id', $this->integer()->null()->after('local_root'));
        }
        if (isset($p->columns['access_key'], $p->columns['secret'])) {
            $now = time();
            foreach ((new \yii\db\Query())->from('{{%storage_profile}}')->all($this->db) as $row) {
                $key = trim((string) $row['access_key']);
                $secret = (string) $row['secret'];
                if ($key === '' && $secret === '') {
                    continue; // права роли сервера: основного доступа нет
                }
                $this->insert('{{%storage_access}}', [
                    'profile_id' => (int) $row['id'], 'name' => 'Основной', 'mode' => 'write', 'access_key' => $key !== '' ? $key : null,
                    'secret' => $secret !== '' ? $secret : null, 'note' => 'перенесено из хранилища', 'created_at' => $now, 'updated_at' => $now,
                ]);
                $this->update('{{%storage_profile}}', ['access_id' => (int) $this->db->getLastInsertID()], ['id' => (int) $row['id']]);
            }
            $this->dropColumn('{{%storage_profile}}', 'access_key');
            $this->dropColumn('{{%storage_profile}}', 'secret');
        }
    }

    public function safeDown()
    {
        echo "m261202_200001_storage_access: откат не поддерживается (ключи перенесены в storage_access).\n";

        return false;
    }
}
