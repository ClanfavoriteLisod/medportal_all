<?php

namespace console\controllers;

use common\components\ldap\LdapAuthenticator;
use common\components\ldap\LdapDirectory;
use common\components\ldap\LdapUserProvisioner;
use common\components\notify\StaffContacts;
use common\models\User;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Предварительный импорт сотрудников из LDAP / Active Directory: читает всех участников групп из groupRoleMap
 * компонента `ldap`, создаёт им учётные записи, выдаёт роли и запоминает адрес почты (атрибут из настройки ldap.mail_attribute, по умолчанию mail) для уведомлений — до первого входа.
 *
 *   php yii ldap-sync/import --dry-run   # показать, кто будет создан и с какими ролями, ничего не записывая
 *   php yii ldap-sync/import             # создать недостающих, обновить ФИО и роли по группам
 *
 * Учётные записи НИКОГДА не удаляются и не блокируются: повторный запуск только добавляет новых и обновляет
 * ФИО/роли у найденных и сопоставляет их с пользователями МИС по логину (справочник МИС должен быть уже загружен). Тех, кого в группах больше нет, команда не трогает. Локальные учётки с тем же логином
 * в доменные не превращаются; отключённые в AD пользователи пропускаются (--include-disabled — не пропускать).
 */
class LdapSyncController extends Controller
{
    public bool $dryRun = false;
    public bool $includeDisabled = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['dryRun', 'includeDisabled']);
    }

    public function optionAliases(): array
    {
        return array_merge(parent::optionAliases(), ['n' => 'dryRun']);
    }

    public function actionImport(): int
    {
        if (!Yii::$app->has('ldap')) {
            $this->stderr("Компонент 'ldap' не настроен в конфиге приложения.\n");

            return ExitCode::CONFIG;
        }
        /** @var LdapAuthenticator $ldap */
        $ldap = Yii::$app->get('ldap');
        if (empty($ldap->groupRoleMap)) {
            $this->stderr("groupRoleMap пуст — нечего импортировать.\n");

            return ExitCode::CONFIG;
        }

        try {
            $conn = LdapDirectory::connect($ldap);
            $people = $this->collect($conn, $ldap);
        } catch (\Throwable $e) {
            $this->stderr('ОШИБКА: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout('Найдено в группах: ' . count($people) . ($this->dryRun ? " (пробный запуск, записи не меняются)\n" : "\n"));

        // создание нужно независимо от autoCreate (он относится ко входу через сайт)
        $ldap->autoCreate = true;
        $provisioner = new LdapUserProvisioner($ldap);
        $stat = ['создано' => 0, 'обновлено' => 0, 'пропущено' => 0, 'связей с МИС' => 0];

        foreach ($people as $found) {
            $roles = $ldap->rolesForGroups($found['groups']);
            $existing = User::findOne(['username' => $found['username']]);
            $line = sprintf('%-24s %-30s %-28s роли: %s', $found['username'], (string) $found['fullName'], (string) ($found['mail'] ?? '(нет почты)'), $roles ? implode(', ', $roles) : '—');

            if ($existing !== null && ($existing->auth_source !== User::AUTH_LDAP || $existing->status !== User::STATUS_ACTIVE)) {
                $this->stdout("  пропуск  $line — " . ($existing->auth_source !== User::AUTH_LDAP ? 'локальная учётка с таким логином' : 'учётка отключена в системе') . "\n");
                $stat['пропущено']++;
                continue;
            }
            if ($this->dryRun) {
                $this->stdout('  ' . ($existing === null ? 'создать ' : 'обновить') . " $line\n");
                $stat[$existing === null ? 'создано' : 'обновлено']++;
                continue;
            }
            if ($provisioner->provision($found) === null) {
                $this->stdout("  ошибка   $line (см. журнал ldap)\n");
                $stat['пропущено']++;
                continue;
            }
            // сразу связать с сотрудником МИС по логину (как при первом входе), не дожидаясь ночной синхронизации
            $user = User::findOne(['username' => $found['username']]);
            if ($user !== null) {
                StaffContacts::set((int) $user->id, $found['mail'] ?? null); // почта для уведомлений сотрудникам
            }
            $linked = $user !== null ? \common\components\mis\MisUserSyncService::matchUser((int) $user->id, $user->username) : 0;
            $stat['связей с МИС'] += $linked;
            $this->stdout('  ' . ($existing === null ? 'создан  ' : 'обновлён') . " $line\n");
            $stat[$existing === null ? 'создано' : 'обновлено']++;
        }

        $this->stdout(implode(', ', array_map(static fn ($k, $v) => "$k: $v", array_keys($stat), $stat)) . "\n");

        return ExitCode::OK;
    }

    /** @return array<string, array{dn: string, username: string, fullName: ?string, mail: ?string, groups: string[]}> по логину */
    private function collect($conn, LdapAuthenticator $ldap): array
    {
        $uacAttr = 'userAccountControl';
        $attrs = array_values(array_unique(array_filter([$ldap->usernameAttribute, $ldap->groupAttribute, $ldap->fullNameAttribute, $uacAttr, LdapDirectory::mailAttribute()], static fn ($a) => $a !== '')));
        $base = str_replace('{username}', '*', $ldap->userFilter);
        $people = [];

        foreach (array_keys($ldap->groupRoleMap) as $key) {
            $groupDn = $this->groupDn($conn, $ldap, (string) $key);
            if ($groupDn === null) {
                $this->stderr("  группа «{$key}» в каталоге не найдена — пропущена\n");
                continue;
            }
            $member = $ldap->nestedGroups
                ? $ldap->groupAttribute . ':1.2.840.113556.1.4.1941:=' . ldap_escape($groupDn, '', LDAP_ESCAPE_FILTER)
                : $ldap->groupAttribute . '=' . ldap_escape($groupDn, '', LDAP_ESCAPE_FILTER);
            $entries = LdapDirectory::search($conn, $ldap, "(&{$base}({$member}))", $attrs);
            $this->stdout("  группа {$groupDn}: " . count($entries) . "\n");

            foreach ($entries as $e) {
                $uac = (int) ($e[strtolower($uacAttr)][0] ?? 0);
                if (!$this->includeDisabled && ($uac & 2)) {
                    continue; // учётка отключена в AD
                }
                $login = (string) ($e[strtolower($ldap->usernameAttribute)][0] ?? '');
                if ($login === '') {
                    continue;
                }
                $groups = [$groupDn];
                $gk = strtolower($ldap->groupAttribute);
                for ($i = 0; $i < ($e[$gk]['count'] ?? 0); $i++) {
                    $groups[] = $e[$gk][$i];
                }
                $login = $ldap->normalizeUsername($login);
                $prev = $people[$login]['groups'] ?? [];
                $people[$login] = [
                    'dn' => $e['dn'],
                    'username' => $login,
                    'fullName' => $ldap->fullNameAttribute !== '' ? ($e[strtolower($ldap->fullNameAttribute)][0] ?? null) : null,
                    'mail' => LdapDirectory::mailOf($e),
                    'groups' => array_values(array_unique(array_merge($prev, $groups))),
                ];
            }
        }
        ksort($people);

        return $people;
    }

    /** Ключ groupRoleMap — полный DN (берём как есть) или просто CN (ищем группу в каталоге). */
    private function groupDn($conn, LdapAuthenticator $ldap, string $key): ?string
    {
        if (str_contains($key, '=')) {
            return $key;
        }
        $f = '(&(|(objectClass=group)(objectClass=groupOfNames)(objectClass=groupOfUniqueNames)(objectClass=posixGroup))(cn=' . ldap_escape($key, '', LDAP_ESCAPE_FILTER) . '))';
        $found = LdapDirectory::search($conn, $ldap, $f, ['cn']);

        return $found[0]['dn'] ?? null;
    }
}
