<?php

declare(strict_types=1);

namespace common\components\ldap;

use Yii;

/**
 * Чтение каталога LDAP / Active Directory служебной учёткой компонента `ldap` (bindDn): подключение, постраничный поиск, адрес почты пользователя.
 * Им пользуются консольный импорт сотрудников (ldap-sync/import) и обновление email сотрудников (StaffContacts).
 */
final class LdapDirectory
{
    /** Атрибут с адресом почты (настройка ldap.mail_attribute, по умолчанию mail). */
    public static function mailAttribute(): string
    {
        $a = trim((string) Yii::$app->settings->get('ldap.mail_attribute'));

        return $a !== '' ? $a : 'mail';
    }

    /** @return resource|\LDAP\Connection */
    public static function connect(LdapAuthenticator $ldap)
    {
        if (!function_exists('ldap_connect')) {
            throw new \RuntimeException('Не загружено расширение php-ldap.');
        }
        if (!$ldap->verifyCertificate && defined('LDAP_OPT_X_TLS_REQUIRE_CERT')) {
            ldap_set_option(null, LDAP_OPT_X_TLS_REQUIRE_CERT, LDAP_OPT_X_TLS_NEVER);
        }
        if ($ldap->caCertFile !== null && defined('LDAP_OPT_X_TLS_CACERTFILE')) {
            ldap_set_option(null, LDAP_OPT_X_TLS_CACERTFILE, $ldap->caCertFile);
        }
        $uri = str_contains($ldap->host, '://') ? $ldap->host : 'ldap://' . $ldap->host;
        if ($ldap->port !== null && !preg_match('/:\d+$/', $uri)) {
            $uri .= ':' . $ldap->port;
        }
        $conn = @ldap_connect($uri);
        if ($conn === false) {
            throw new \RuntimeException("Не удалось разобрать адрес LDAP-сервера «{$ldap->host}».");
        }
        ldap_set_option($conn, LDAP_OPT_PROTOCOL_VERSION, 3);
        ldap_set_option($conn, LDAP_OPT_REFERRALS, 0);
        ldap_set_option($conn, LDAP_OPT_NETWORK_TIMEOUT, $ldap->timeout);
        if ($ldap->startTls && !@ldap_start_tls($conn)) {
            throw new \RuntimeException('StartTLS не удался: ' . ldap_error($conn));
        }
        $bound = $ldap->bindDn === null || $ldap->bindDn === '' ? @ldap_bind($conn) : @ldap_bind($conn, $ldap->bindDn, (string) $ldap->bindPassword);
        if (!$bound) {
            throw new \RuntimeException('Не удалось войти служебной учёткой (bindDn): ' . ldap_error($conn));
        }

        return $conn;
    }

    /** Поиск с постраничным чтением (AD отдаёт не больше 1000 записей за раз). */
    public static function search($conn, LdapAuthenticator $ldap, string $filter, array $attrs): array
    {
        $rows = [];
        $cookie = '';
        do {
            $ctl = defined('LDAP_CONTROL_PAGEDRESULTS')
                ? [['oid' => LDAP_CONTROL_PAGEDRESULTS, 'iscritical' => false, 'value' => ['size' => 500, 'cookie' => $cookie]]]
                : [];
            $res = @ldap_search($conn, $ldap->baseDn, $filter, $attrs, 0, 0, 0, LDAP_DEREF_NEVER, $ctl);
            if ($res === false) {
                throw new \RuntimeException('Ошибка поиска (baseDn/фильтр?): ' . ldap_error($conn));
            }
            $entries = ldap_get_entries($conn, $res);
            for ($i = 0; $i < ($entries['count'] ?? 0); $i++) {
                $rows[] = $entries[$i];
            }
            $cookie = '';
            if ($ctl) {
                ldap_parse_result($conn, $res, $code, $matched, $err, $refs, $controls);
                $cookie = $controls[LDAP_CONTROL_PAGEDRESULTS]['value']['cookie'] ?? '';
            }
        } while ($cookie !== '' && $cookie !== null);

        return $rows;
    }

    /** Почта из записи каталога (результат search) или null. */
    public static function mailOf(array $entry): ?string
    {
        $v = trim((string) ($entry[strtolower(self::mailAttribute())][0] ?? ''));

        return $v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL) !== false ? mb_strtolower($v) : null;
    }

    /**
     * Почта пользователей по логинам одним подключением: [логин => почта|null]. Логин не найден в каталоге — ключа в ответе нет.
     *
     * @param string[] $usernames
     * @return array<string,?string>
     */
    public static function mailsByLogin(LdapAuthenticator $ldap, array $usernames): array
    {
        $conn = self::connect($ldap);
        $out = [];
        try {
            foreach ($usernames as $login) {
                $filter = str_replace('{username}', ldap_escape((string) $login, '', LDAP_ESCAPE_FILTER), $ldap->userFilter);
                $rows = self::search($conn, $ldap, $filter, [self::mailAttribute()]);
                if ($rows !== []) {
                    $out[(string) $login] = self::mailOf($rows[0]);
                }
            }
        } finally {
            @ldap_close($conn);
        }

        return $out;
    }
}
