<?php

use yii\db\Migration;

/**
 * Этап 1 spec/MODULES.md: состояние модулей (system_module), группы доступа (access_group + группы каталога access_group_dn)
 * и личные права (access_grant). Нынешние роли medadmin, doctor, admin переносятся в группы 1:1 (имя группы = имя роли RBAC,
 * права не меняются) вместе со всеми группами каталога из ldap.groupRoleMap файла конфигурации. Повторно безопасна.
 */
class m261201_100001_modules_access extends Migration
{
    private const OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');

        if ($this->db->getTableSchema('{{%system_module}}', true) === null) {
            // строки нет — модуль включён
            $this->createTable('{{%system_module}}', [
                'id' => $this->string(40)->notNull(),
                'enabled' => $this->boolean()->notNull()->defaultValue(1),
                'updated_by' => $this->integer()->null(),
                'updated_at' => $this->integer()->null(),
                'PRIMARY KEY ([[id]])',
            ], self::OPTIONS);
        }

        if ($this->db->getTableSchema('{{%access_group}}', true) === null) {
            $this->createTable('{{%access_group}}', [
                'id' => $this->primaryKey(),
                'name' => $this->string(64)->notNull(),          // = имя роли RBAC
                'title' => $this->string(255)->notNull(),
                'description' => $this->text()->null(),
                'created_at' => $this->integer()->notNull(),
                'updated_at' => $this->integer()->notNull(),
            ], self::OPTIONS);
            $this->createIndex('ux_access_group_name', '{{%access_group}}', 'name', true);
        }

        if ($this->db->getTableSchema('{{%access_group_dn}}', true) === null) {
            // группы каталога группы доступа (DN или CN) → ldap.groupRoleMap; одна группа каталога — одной группе доступа
            $this->createTable('{{%access_group_dn}}', [
                'id' => $this->primaryKey(),
                'group_id' => $this->integer()->notNull(),
                'dn' => $this->string(512)->notNull(),
                'created_at' => $this->integer()->notNull(),
            ], self::OPTIONS);
            $this->createIndex('ux_access_group_dn_dn', '{{%access_group_dn}}', 'dn', true);
            $this->createIndex('ix_access_group_dn_group', '{{%access_group_dn}}', 'group_id');
        }

        if ($this->db->getTableSchema('{{%access_grant}}', true) === null) {
            // личное дополнительное право: само право выдаётся в RBAC напрямую, здесь — кто и зачем
            $this->createTable('{{%access_grant}}', [
                'id' => $this->primaryKey(),
                'user_id' => $this->integer()->notNull(),
                'item_name' => $this->string(64)->notNull(),
                'granted_by' => $this->integer()->null(),
                'granted_at' => $this->integer()->notNull(),
                'note' => $this->string(255)->null(),
            ], self::OPTIONS);
            $this->createIndex('ux_access_grant_user_item', '{{%access_grant}}', ['user_id', 'item_name'], true);
        }

        $this->migrateRoles();
    }

    public function safeDown()
    {
        foreach (['access_grant', 'access_group_dn', 'access_group', 'system_module'] as $t) {
            if ($this->db->getTableSchema('{{%' . $t . '}}', true) !== null) {
                $this->dropTable('{{%' . $t . '}}');
            }
        }
    }

    private function migrateRoles(): void
    {
        // на новой установке ролей ещё нет — их оформит clinic-rbac/init
        \common\components\rbac\AccessGroups::adoptRoles(['medadmin', 'doctor', 'admin']);
    }
}
