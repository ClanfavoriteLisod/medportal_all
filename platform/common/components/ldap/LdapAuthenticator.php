<?php

namespace common\components\ldap;

use yii\base\Component;
use yii\base\InvalidConfigException;

/**
 * Проверка логина/пароля по LDAP / Active Directory через расширение
 * php-ldap (сторонних библиотек нет).
 *
 * Схема: служебной учёткой (bindDn) ищем пользователя по userFilter,
 * получаем его DN и группы, затем отдельным соединением пробуем bind
 * от имени самого пользователя с введённым паролем.
 *
 * Пример компонента (лучше в common/config/main-local.php — там секреты):
 *   'ldap' => [
 *       'class' => common\components\ldap\LdapAuthenticator::class,
 *       'enabled' => true,
 *       'host' => 'ldaps://dc.example.local',        // или ldap://dc.example.local
 *       'baseDn' => 'DC=example,DC=local',
 *       'bindDn' => 'CN=svc-app,OU=Service,DC=example,DC=local',
 *       'bindPassword' => '***',
 *       'groupRoleMap' => [
 *           'CN=App-Admins,OU=Groups,DC=example,DC=local' => 'admin',
 *           'App-Users' => 'user',                   // можно просто CN группы
 *       ],
 *       'autoCreate' => true,
 *   ],
 * Проверить настройки без входа через сайт: php yii ldap/test <логин>
 */
class LdapAuthenticator extends Component
{
    /** Выключено — вход только локальный. */
    public bool $enabled = false;
    /** ldap://host, ldaps://host или просто host (тогда ldap://). */
    public string $host = '';
    public ?int $port = null;
    public bool $startTls = false;
    /** false — не проверять сертификат сервера (только для отладки!). */
    public bool $verifyCertificate = true;
    /** Файл корневого сертификата, если каталог использует внутренний CA. */
    public ?string $caCertFile = null;
    public string $baseDn = '';
    public ?string $bindDn = null;
    public ?string $bindPassword = null;
    /** {username} подставляется с экранированием. Для OpenLDAP: (&(objectClass=inetOrgPerson)(uid={username})) */
    public string $userFilter = '(&(objectClass=user)(sAMAccountName={username}))';
    /** Атрибут с "каноническим" логином (для OpenLDAP — uid). */
    public string $usernameAttribute = 'sAMAccountName';
    /** ФИО пользователя — для AD обычно displayName, для OpenLDAP — cn. Пусто — не запрашивать, ФИО не заполняется из LDAP. */
    public string $fullNameAttribute = 'displayName';
    public string $groupAttribute = 'memberOf';
    /** Active Directory: учитывать вложенные группы (только для ключей groupRoleMap в виде полного DN). */
    public bool $nestedGroups = false;
    /** группа (DN или просто CN) => имя роли RBAC. Пусто — роли ведутся вручную. */
    public array $groupRoleMap = [];
    /** Роль новому пользователю, если ни одна группа не подошла (только при создании). */
    public ?string $defaultRole = null;
    /** Создавать учётку при первом успешном входе доменного пользователя. */
    public bool $autoCreate = false;
    public int $timeout = 5;

    /**
     * Вход без ввода пароля (SSO): имя пользователя приходит от веб-сервера
     * после Windows/Kerberos-аутентификации (переменная REMOTE_USER) — пароль
     * приложение не видит. Работает только если веб-сервер сам требует
     * аутентификацию на адресе site/sso (Apache: mod_authnz_sspi / mod_auth_gssapi; IIS: Windows Authentication).
     */
    public bool $ssoEnabled = false;
    /** Со страницы входа сразу перенаправлять на SSO (обычная форма — по ?manual=1). */
    public bool $ssoAuto = false;
    /** Переменная окружения веб-сервера с именем пользователя. Заголовки (HTTP_*) недопустимы — их подделывает клиент. */
    public string $ssoServerVariable = 'REMOTE_USER';

    public function init()
    {
        parent::init();

        if ($this->enabled) {
            if (!extension_loaded('ldap')) {
                throw new InvalidConfigException('LDAP включён, но не загружено расширение php-ldap (extension=ldap в php.ini).');
            }
            if ($this->host === '' || $this->baseDn === '') {
                throw new InvalidConfigException('Для LDAP нужно указать host и baseDn.');
            }
            if ($this->ssoEnabled && str_starts_with(strtoupper($this->ssoServerVariable), 'HTTP_')) {
                throw new InvalidConfigException('ssoServerVariable не может быть HTTP-заголовком (HTTP_*): его подделывает клиент.');
            }
        }
    }

    /**
     * Имя пользователя, которое передал веб-сервер после Windows/Kerberos-
     * аутентификации ("DOMAIN\ivan", "ivan@EXAMPLE.LOCAL" -> "ivan"), либо null.
     * Читается только из окружения сервера ($_SERVER без HTTP_-заголовков).
     */
    public function ssoUsername(): ?string
    {
        // Один REDIRECT_-префикс добавляет каждый внутренний редирект Apache
        // (mod_rewrite ИЛИ auth-модуль). Если запрос до PHP идёт через
        // несколько таких хопов подряд (например .htaccess в корне сайта
        // -> backend/web/index.php -> ещё раз через ЧПУ-.htaccess внутри
        // backend/web), префиксов накапливается несколько —
        // REDIRECT_REDIRECT_REMOTE_USER и т.д. Проверяем все уровни, а не
        // только один.
        $prefix = '';
        for ($i = 0; $i <= 5; $i++) {
            $value = $_SERVER[$prefix . $this->ssoServerVariable] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $username = $this->normalizeUsername($value);

                return $username !== '' ? $username : null;
            }
            $prefix .= 'REDIRECT_';
        }

        return null;
    }

    /** "DOMAIN\ivan" и "ivan@example.local" -> "ivan" */
    public function normalizeUsername(string $login): string
    {
        $login = trim($login);
        if (str_contains($login, '\\')) {
            $login = substr($login, strrpos($login, '\\') + 1);
        } elseif (str_contains($login, '@')) {
            $login = substr($login, 0, strpos($login, '@'));
        }

        return $login;
    }

    /**
     * @return array{dn: string, username: string, groups: string[]}|null null — логин/пароль не подошли
     * @throws LdapException если каталог недоступен или настроен неверно
     */
    public function authenticate(string $login, string $password): ?array
    {
        $username = $this->normalizeUsername($login);

        // Пустой пароль в LDAP = анонимный bind, который "успешен" — не пускаем.
        if ($username === '' || $password === '' || str_contains($password, "\0")) {
            return null;
        }

        $found = $this->lookupUser($username);
        if ($found === null) {
            return null;
        }

        $conn = $this->connect();
        if (@ldap_bind($conn, $found['dn'], $password)) {
            return $found;
        }
        if (ldap_errno($conn) === 49) { // Invalid credentials
            return null;
        }

        throw new LdapException('Ошибка проверки пароля в каталоге: ' . ldap_error($conn));
    }

    /**
     * Найти пользователя служебной учёткой (без проверки пароля) —
     * используется и для входа, и для диагностики (php yii ldap/test).
     *
     * @return array{dn: string, username: string, fullName: ?string, groups: string[]}|null
     * @throws LdapException
     */
    public function lookupUser(string $username): ?array
    {
        $conn = $this->connect();

        $bound = $this->bindDn === null || $this->bindDn === ''
            ? @ldap_bind($conn)
            : @ldap_bind($conn, $this->bindDn, (string) $this->bindPassword);
        if (!$bound) {
            throw new LdapException('Не удалось войти служебной учёткой (bindDn): ' . ldap_error($conn));
        }

        $filter = str_replace('{username}', ldap_escape($username, '', LDAP_ESCAPE_FILTER), $this->userFilter);
        $attributes = array_values(array_unique(array_filter([
            $this->usernameAttribute,
            $this->groupAttribute,
            $this->fullNameAttribute,
        ], static fn($a) => $a !== '')));

        $search = @ldap_search($conn, $this->baseDn, $filter, $attributes, 0, 0, $this->timeout);
        if ($search === false) {
            throw new LdapException('Ошибка поиска пользователя (baseDn/userFilter?): ' . ldap_error($conn));
        }

        $entries = ldap_get_entries($conn, $search);
        if ($entries === false || $entries['count'] === 0) {
            return null;
        }
        if ($entries['count'] > 1) {
            \Yii::warning("LDAP: по фильтру для «{$username}» найдено несколько записей — вход отклонён.", 'ldap');

            return null;
        }

        $entry = $entries[0];
        $dn = $entry['dn'];

        $groups = [];
        $groupKey = strtolower($this->groupAttribute);
        if (isset($entry[$groupKey])) {
            for ($i = 0; $i < $entry[$groupKey]['count']; $i++) {
                $groups[] = $entry[$groupKey][$i];
            }
        }
        if ($this->nestedGroups) {
            $groups = array_merge($groups, $this->nestedGroupMatches($conn, $dn));
        }

        $fullName = null;
        if ($this->fullNameAttribute !== '') {
            $fullNameKey = strtolower($this->fullNameAttribute);
            $fullName = $entry[$fullNameKey][0] ?? null;
        }

        return [
            'dn' => $dn,
            'username' => $entry[strtolower($this->usernameAttribute)][0] ?? $username,
            'fullName' => $fullName,
            'groups' => array_values(array_unique($groups)),
        ];
    }

    /** @param string[] $groups DN групп пользователя @return string[] имена ролей по groupRoleMap */
    public function rolesForGroups(array $groups): array
    {
        $roles = [];
        foreach ($this->groupRoleMap as $mapKey => $roleName) {
            foreach ($groups as $groupDn) {
                if ($this->groupMatches((string) $mapKey, $groupDn)) {
                    $roles[] = $roleName;
                    break;
                }
            }
        }

        return array_values(array_unique($roles));
    }

    private function groupMatches(string $mapKey, string $groupDn): bool
    {
        if (str_contains($mapKey, '=')) {
            return $this->normalizeDn($mapKey) === $this->normalizeDn($groupDn);
        }

        // ключ без "=" — считаем именем группы (CN)
        return preg_match('/^cn=((?:\\\\.|[^,])+)/i', $groupDn, $m) === 1
            && mb_strtolower(stripslashes($m[1])) === mb_strtolower($mapKey);
    }

    private function normalizeDn(string $dn): string
    {
        return mb_strtolower(preg_replace('/\s*,\s*/', ',', trim($dn)));
    }

    /**
     * Active Directory: вхождение в группу с учётом вложенности
     * (LDAP_MATCHING_RULE_IN_CHAIN) — для ключей groupRoleMap вида полного DN.
     *
     * @return string[]
     */
    private function nestedGroupMatches($conn, string $userDn): array
    {
        $found = [];
        foreach (array_keys($this->groupRoleMap) as $mapKey) {
            if (!str_contains((string) $mapKey, '=')) {
                continue;
            }
            $filter = '(memberOf:1.2.840.113556.1.4.1941:=' . ldap_escape((string) $mapKey, '', LDAP_ESCAPE_FILTER) . ')';
            $result = @ldap_read($conn, $userDn, $filter, ['dn']);
            if ($result !== false && ldap_count_entries($conn, $result) > 0) {
                $found[] = (string) $mapKey;
            }
        }

        return $found;
    }

    private function uri(): string
    {
        $uri = str_contains($this->host, '://') ? $this->host : 'ldap://' . $this->host;
        if ($this->port !== null && !preg_match('/:\d+$/', $uri)) {
            $uri .= ':' . $this->port;
        }

        return $uri;
    }

    /** @return \LDAP\Connection|resource */
    private function connect()
    {
        if (!function_exists('ldap_connect')) {
            throw new LdapException('Не загружено расширение php-ldap.');
        }

        if (!$this->verifyCertificate && defined('LDAP_OPT_X_TLS_REQUIRE_CERT')) {
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_NEVER);
        }
        if ($this->caCertFile !== null && defined('LDAP_OPT_X_TLS_CACERTFILE')) {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $this->caCertFile);
        }

        $conn = @ldap_connect($this->uri());
        if ($conn === false) {
            throw new LdapException("Не удалось разобрать адрес LDAP-сервера «{$this->host}».");
        }

        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, $this->timeout);
        ldap_set_option($conn, LDAP_OPT_TIMELIMIT, $this->timeout);

        if ($this->startTls && !@ldap_start_tls($conn)) {
            throw new LdapException('StartTLS не удался: ' . ldap_error($conn));
        }

        return $conn;
    }
}
