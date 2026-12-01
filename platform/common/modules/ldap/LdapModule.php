<?php
// namespace common\modules\ldap

declare(strict_types=1);

namespace common\modules\ldap;

use common\modules\AppModule;

/** AD / LDAP: Вход сотрудников через домен, Kerberos SSO, группы доступа из AD, почта сотрудников. Настройки — settings.php рядом. */
final class LdapModule extends AppModule
{
    public function id(): string
    {
        return 'ldap';
    }

    public function title(): string
    {
        return 'AD / LDAP';
    }

    public function description(): string
    {
        return 'Вход сотрудников через домен, Kerberos SSO, группы доступа из AD, почта сотрудников';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }
}
