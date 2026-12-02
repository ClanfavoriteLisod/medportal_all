<?php

use common\components\ldap\LdapConfig;
use common\components\rbac\AccessGroups;
use common\components\security\SystemSecret;
use common\models\AccessGroup;
use yii\db\Migration;
use yii\db\Query;

/**
 * Настройки входа через домен — в БД (модуль «AD / LDAP»): секреты system_secret; группы каталога групп доступа — access_group_dn
 * (раньше одна, в access_group.ad_dn). Секция `ldap` файла конфигурации копируется в настройки модуля один раз:
 * параметры — в ldap.*, пароль служебной учётки — зашифрованным, groupRoleMap — в группы доступа; затем ldap.source = db.
 * Не удалось (нет ключа шифрования …) — остаётся ldap.source = file, вход работает как раньше. Повторно безопасна.
 */
class m261201_120001_ldap_settings_db extends Migration
{
    private const OPTIONS = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';

    public function safeUp()
    {
        $this->execute('SET SESSION lock_wait_timeout = 120');

        if ($this->db->getTableSchema('{{%system_secret}}', true) === null) {
            $this->createTable('{{%system_secret}}', [
                'name' => $this->string(64)->notNull(),
                'value' => $this->text()->notNull(), // SecretBox
                'updated_by' => $this->integer()->null(),
                'updated_at' => $this->integer()->notNull(),
                'PRIMARY KEY ([[name]])',
            ], self::OPTIONS);
        }

        if ($this->db->getTableSchema('{{%access_group_dn}}', true) === null) {
            $this->createTable('{{%access_group_dn}}', [
                'id' => $this->primaryKey(),
                'group_id' => $this->integer()->notNull(),
                'dn' => $this->string(512)->notNull(),
                'created_at' => $this->integer()->notNull(),
            ], self::OPTIONS);
            $this->createIndex('ux_access_group_dn_dn', '{{%access_group_dn}}', 'dn', true);
            $this->createIndex('ix_access_group_dn_group', '{{%access_group_dn}}', 'group_id');
        }

        // ранняя версия этапа 1: одна группа каталога в access_group.ad_dn
        $schema = $this->db->getTableSchema('{{%access_group}}', true);
        if ($schema !== null && $schema->getColumn('ad_dn') !== null) {
            foreach ((new Query())->select(['id', 'ad_dn'])->from('{{%access_group}}')->where(['not', ['ad_dn' => null]])->all($this->db) as $r) {
                $dn = trim((string) $r['ad_dn']);
                if ($dn !== '' && !(new Query())->from('{{%access_group_dn}}')->where(['dn' => $dn])->exists($this->db)) {
                    $this->insert('{{%access_group_dn}}', ['group_id' => (int) $r['id'], 'dn' => $dn, 'created_at' => time()]);
                }
            }
            $this->dropColumn('{{%access_group}}', 'ad_dn');
            if ($schema->getColumn('source') !== null) {
                $this->dropColumn('{{%access_group}}', 'source');
            }
            $this->db->getSchema()->refreshTableSchema('{{%access_group}}');
        }

        $this->importFileConfig();
    }

    public function safeDown()
    {
        if ($this->db->getTableSchema('{{%system_secret}}', true) !== null) {
            $this->dropTable('{{%system_secret}}');
        }
    }

    private function importFileConfig(): void
    {
        $settings = Yii::$app->settings;
        if (!array_key_exists('ldap.source', $settings->definitions())) {
            echo "    настройки ldap.source в этом приложении нет (LDAP не переносится из файла).\n";

            return;
        }
        if ((new Query())->from('{{%setting}}')->where(['name' => 'ldap.source'])->exists($this->db)) {
            echo "    ldap.source уже задан — секция ldap файла не копируется.\n";

            return;
        }
        $file = LdapConfig::fileDefinition();
        if ($file === null) {
            // в файле ничего нет: сразу настраиваем из backend (вход через домен выключен, пока не включат)
            $settings->set('ldap.source', 'db');
            echo "    секции ldap в файле нет: настройки входа через домен — в backend (Модули → AD / LDAP).\n";

            return;
        }

        $password = (string) ($file['bindPassword'] ?? '');
        if ($password !== '') {
            try {
                SystemSecret::set(LdapConfig::SECRET, $password);
            } catch (\Throwable $e) {
                echo '    ВНИМАНИЕ: пароль служебной учётки не сохранён (' . $e->getMessage() . "). Вход через домен остаётся из файла (ldap.source = file).\n";

                return;
            }
        }

        foreach (LdapConfig::MAP as $setting => $prop) {
            $value = $file[$prop] ?? null;
            if ($value === null) {
                continue; // нет в файле — значение по умолчанию (совпадает с Core)
            }
            try {
                $settings->set($setting, $value);
            } catch (\Throwable $e) {
                echo "    ВНИМАНИЕ: {$prop} не перенесён: " . $e->getMessage() . "\n";
            }
        }

        $auth = Yii::$app->authManager;
        foreach ((array) ($file['groupRoleMap'] ?? []) as $dn => $roleName) {
            $roleName = (string) $roleName;
            $group = AccessGroup::findOne(['name' => $roleName]);
            if ($group === null) {
                $role = $auth->getRole($roleName);
                if ($role === null) {
                    echo "    ВНИМАНИЕ: группа каталога «{$dn}» сопоставлена несуществующей роли «{$roleName}» — не перенесена.\n";
                    continue;
                }
                $group = new AccessGroup(['name' => $roleName, 'title' => (string) ($role->description ?: $roleName)]);
                $group->save(false);
            }
            AccessGroups::addDn($group, (string) $dn);
        }

        $settings->set('ldap.source', 'db');
        echo "    секция ldap файла перенесена в настройки модуля «AD / LDAP»; её можно удалить из файла конфигурации.\n";
    }
}
