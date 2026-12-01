<?php

declare(strict_types=1);

namespace common\components\rbac;

use common\components\ldap\LdapDirectory;
use common\models\AccessGroup;
use common\models\AuditLog;
use common\models\User;
use common\modules\ModuleRegistry;
use InvalidArgumentException;
use Yii;
use yii\db\Query;
use yii\rbac\Item;

/**
 * Группы доступа и личные права (spec/MODULES.md, раздел 3). Группа = роль RBAC + группы каталога (access_group_dn):
 * из них собирается ldap.groupRoleMap (LdapConfig), по нему Core сам выдаёт и снимает роли при входе и в ldap-sync.
 */
final class AccessGroups
{
    /** @return array<string,string> группа каталога (DN или CN) => роль (таблиц нет — пусто) */
    public static function directoryMap(): array
    {
        try {
            return (new Query())->select(['g.name', 'd.dn'])->from(['d' => '{{%access_group_dn}}'])
                ->innerJoin(['g' => '{{%access_group}}'], 'g.id = d.group_id')
                ->orderBy(['d.id' => SORT_ASC])->indexBy('dn')->column(Yii::$app->db);
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Оформить существующие роли RBAC группами 1:1 (нынешние medadmin, doctor, admin): имя = роль, права не меняются.
     * Группы каталога — все ключи groupRoleMap секции `ldap` файла конфигурации, сопоставленные этой роли.
     * Уже оформленные и отсутствующие роли пропускаются.
     *
     * @param string[] $roles
     * @return string[] для каких ролей созданы группы
     */
    public static function adoptRoles(array $roles): array
    {
        $map = (array) (\common\components\ldap\LdapConfig::fileDefinition()['groupRoleMap'] ?? []);
        $auth = Yii::$app->authManager;
        $created = [];
        foreach ($roles as $name) {
            $role = $auth->getRole($name);
            if ($role === null || AccessGroup::find()->where(['name' => $name])->exists()) {
                continue;
            }
            $group = new AccessGroup(['name' => $name, 'title' => (string) ($role->description ?: $name)]);
            $group->save(false);
            foreach (array_keys(array_filter($map, static fn ($r): bool => $r === $name)) as $dn) {
                self::addDn($group, (string) $dn);
            }
            $created[] = $name;
        }

        return $created;
    }

    /** Добавить группе группу каталога; уже привязанная (к этой или другой группе) — false. */
    public static function addDn(AccessGroup $group, string $dn): bool
    {
        $dn = trim($dn);
        if ($dn === '' || (new Query())->from('{{%access_group_dn}}')->where(['dn' => $dn])->exists(Yii::$app->db)) {
            return false;
        }
        Yii::$app->db->createCommand()->insert('{{%access_group_dn}}', ['group_id' => $group->id, 'dn' => $dn, 'created_at' => time()])->execute();

        return true;
    }

    /** Роль RBAC группы: создать, если её нет; подпись роли = название группы. */
    public static function ensureRole(AccessGroup $group): Item
    {
        $auth = Yii::$app->authManager;
        $role = $auth->getRole($group->name);
        if ($role === null) {
            $role = $auth->createRole($group->name);
            $role->description = $group->title;
            $auth->add($role);
            AuditLog::log('rbac_role', $group->name, AuditLog::ACTION_CREATE);
        } elseif ($role->description !== $group->title) {
            $role->description = $group->title;
            $auth->update($group->name, $role);
        }

        return $role;
    }

    /** Удалить группу и её роль. Нельзя — роли ядра и группы с участниками. */
    public static function delete(AccessGroup $group): void
    {
        if ($group->isProtected()) {
            throw new InvalidArgumentException('Группу ядра удалить нельзя.');
        }
        $auth = Yii::$app->authManager;
        $n = count($auth->getUserIdsByRole($group->name));
        if ($n > 0) {
            throw new InvalidArgumentException("В группе есть пользователи ({$n}) — сначала уберите их (или группу в каталоге).");
        }
        $role = $auth->getRole($group->name);
        if ($role !== null) {
            $auth->remove($role);
            AuditLog::log('rbac_role', $group->name, AuditLog::ACTION_DELETE);
        }
        $group->delete();
    }

    /**
     * Все права, разложенные по модулям: '' — общие (не модульные: accessFrontend, manageSystem…).
     * Права выключенных модулей тоже показываются (их можно раздать заранее).
     *
     * @return array<string,array<string,string>> модуль => [право => подпись]
     */
    public static function permissionsByModule(): array
    {
        $out = ['' => []];
        foreach (ModuleRegistry::all() as $id => $m) {
            $out[$id] = [];
        }
        foreach (Yii::$app->authManager->getPermissions() as $name => $p) {
            $out[ModuleRegistry::moduleOfPermission($name) ?? ''][$name] = (string) ($p->description ?: $name);
        }
        foreach ($out as &$list) {
            ksort($list);
        }
        unset($list);

        return array_filter($out, static fn (array $l): bool => $l !== []);
    }

    /** @return string[] права, выданные роли напрямую */
    public static function rolePermissions(string $role): array
    {
        return array_keys(array_filter(
            Yii::$app->authManager->getChildren($role),
            static fn (Item $c): bool => $c->type === Item::TYPE_PERMISSION
        ));
    }

    /**
     * Права группы — ровно $permissions (вложенные роли не трогаем). У группы admin право manageSystem не снимается:
     * иначе в backend не войдёт никто.
     *
     * @param string[] $permissions
     */
    public static function setPermissions(AccessGroup $group, array $permissions): void
    {
        $auth = Yii::$app->authManager;
        $role = self::ensureRole($group);
        $known = $auth->getPermissions();
        $want = array_values(array_intersect(array_unique(array_map('strval', $permissions)), array_keys($known)));
        if ($group->name === 'admin' && !in_array('manageSystem', $want, true) && isset($known['manageSystem'])) {
            $want[] = 'manageSystem';
        }
        $have = self::rolePermissions($group->name);
        foreach (array_diff($want, $have) as $p) {
            $auth->addChild($role, $known[$p]);
        }
        foreach (array_diff($have, $want) as $p) {
            $auth->removeChild($role, $known[$p]);
        }
        if ($want != $have) {
            AuditLog::log('rbac_role', $group->name, AuditLog::ACTION_UPDATE, ['permissions' => [array_values($have), array_values($want)]]);
        }
    }

    /** @return User[] участники группы (у кого есть роль) */
    public static function members(string $role): array
    {
        $ids = array_map('intval', Yii::$app->authManager->getUserIdsByRole($role));

        return $ids === [] ? [] : User::find()->where(['id' => $ids])->orderBy(['username' => SORT_ASC])->all();
    }

    /**
     * Группы каталога по части имени — для «Создать из каталога».
     *
     * @return array<int,array{dn:string,cn:string,description:string}>
     */
    public static function searchDirectory(string $q): array
    {
        $q = trim($q);
        if (mb_strlen($q) < 2) {
            return [];
        }
        // работающий компонент; если вход через домен выключен — собранный из настроек модуля (чтобы готовить группы заранее)
        $ldap = Yii::$app->has('ldap') ? Yii::$app->get('ldap') : null;
        if ($ldap === null || !$ldap->enabled) {
            $ldap = \common\components\ldap\LdapConfig::buildForTest();
        }
        $conn = LdapDirectory::connect($ldap);
        try {
            $filter = '(&(objectClass=group)(|(cn=*' . ldap_escape($q, '', LDAP_ESCAPE_FILTER) . '*)(description=*' . ldap_escape($q, '', LDAP_ESCAPE_FILTER) . '*)))';
            $rows = LdapDirectory::search($conn, $ldap, $filter, ['dn', 'cn', 'description']);
        } finally {
            @ldap_unbind($conn);
        }
        $out = [];
        foreach (array_slice($rows, 0, 50) as $r) {
            $out[] = ['dn' => (string) ($r['dn'] ?? ''), 'cn' => (string) ($r['cn'][0] ?? ''), 'description' => (string) ($r['description'][0] ?? '')];
        }
        usort($out, static fn ($a, $b) => strcasecmp($a['cn'], $b['cn']));

        return $out;
    }

    // ------------------------------------------------------------------ личные права

    /** @return array<int,array{item_name:string,granted_by:?int,granted_at:int,note:?string}> */
    public static function grants(int $userId): array
    {
        return (new Query())->from('{{%access_grant}}')->where(['user_id' => $userId])->orderBy(['item_name' => SORT_ASC])->all();
    }

    /** Личное дополнительное право: назначается в RBAC напрямую, в access_grant — кто, когда и зачем. */
    public static function grant(int $userId, string $permission, ?string $note, ?int $by): void
    {
        $auth = Yii::$app->authManager;
        $p = $auth->getPermission($permission) ?? throw new InvalidArgumentException("Нет права «{$permission}».");
        if ($auth->getAssignment($permission, $userId) === null) {
            $auth->assign($p, $userId);
        }
        $db = Yii::$app->db;
        $row = ['granted_by' => $by, 'granted_at' => time(), 'note' => ($note = trim((string) $note)) !== '' ? $note : null];
        if ((new Query())->from('{{%access_grant}}')->where(['user_id' => $userId, 'item_name' => $permission])->exists($db)) {
            $db->createCommand()->update('{{%access_grant}}', $row, ['user_id' => $userId, 'item_name' => $permission])->execute();
        } else {
            $db->createCommand()->insert('{{%access_grant}}', ['user_id' => $userId, 'item_name' => $permission] + $row)->execute();
        }
        AuditLog::log('user_role', $userId, AuditLog::ACTION_CREATE, ['permission' => [null, $permission]]);
    }

    public static function revoke(int $userId, string $permission): void
    {
        $auth = Yii::$app->authManager;
        $p = $auth->getPermission($permission);
        if ($p !== null && $auth->getAssignment($permission, $userId) !== null) {
            if ($permission === 'manageSystem' && self::otherManagers($userId) === 0) {
                throw new InvalidArgumentException('Это последний, кто может управлять системой, — право не снимается.');
            }
            $auth->revoke($p, $userId);
        }
        Yii::$app->db->createCommand()->delete('{{%access_grant}}', ['user_id' => $userId, 'item_name' => $permission])->execute();
        AuditLog::log('user_role', $userId, AuditLog::ACTION_DELETE, ['permission' => [$permission, null]]);
    }

    /** Сколько ещё активных пользователей (кроме $userId) могут управлять системой. */
    private static function otherManagers(int $userId): int
    {
        $auth = Yii::$app->authManager;
        $n = 0;
        foreach (User::find()->where(['status' => User::STATUS_ACTIVE])->andWhere(['<>', 'id', $userId])->select('id')->column() as $id) {
            if ($auth instanceof ViewAsAuthManager ? $auth->realCheckAccess($id, 'manageSystem') : $auth->checkAccess($id, 'manageSystem')) {
                $n++;
            }
        }

        return $n;
    }
}
