<?php

namespace console\controllers;

use common\components\ldap\LdapAuthenticator;
use common\components\ldap\LdapException;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Диагностика LDAP без входа через сайт.
 *
 *   php yii ldap/test ivan            -- служебная учётка, поиск пользователя, группы, роли
 *   php yii ldap/test ivan "пароль"   -- плюс проверка пароля (пароль попадёт в историю оболочки!)
 */
class LdapController extends Controller
{
    public function actionTest(string $username, ?string $password = null): int
    {
        if (!Yii::$app->has('ldap')) {
            $this->stderr("Компонент 'ldap' не настроен в конфиге приложения.\n");

            return ExitCode::CONFIG;
        }

        /** @var LdapAuthenticator $ldap */
        $ldap = Yii::$app->get('ldap');

        $this->stdout('Расширение php-ldap: ' . (extension_loaded('ldap') ? 'загружено' : 'НЕ загружено') . "\n");
        $this->stdout('enabled:   ' . ($ldap->enabled ? 'да' : 'нет (вход через сайт выключен, но тест выполнится)') . "\n");
        $this->stdout("host:      {$ldap->host}" . ($ldap->port ? ":{$ldap->port}" : '') . ($ldap->startTls ? ' (+StartTLS)' : '') . "\n");
        $this->stdout("baseDn:    {$ldap->baseDn}\n");
        $this->stdout('bindDn:    ' . ($ldap->bindDn ?: '(анонимно)') . "\n");
        $this->stdout("фильтр:    {$ldap->userFilter}\n\n");

        $normalized = $ldap->normalizeUsername($username);

        try {
            $found = $ldap->lookupUser($normalized);
        } catch (LdapException $e) {
            $this->stderr('ОШИБКА: ' . $e->getMessage() . "\n");

            return ExitCode::UNSPECIFIED_ERROR;
        }

        if ($found === null) {
            $this->stderr("Пользователь «{$normalized}» не найден (или найдено несколько записей). Проверьте baseDn и userFilter.\n");

            return ExitCode::DATAERR;
        }

        $this->stdout("Найден:  {$found['dn']}\n");
        $this->stdout("Логин:   {$found['username']}\n");
        $this->stdout('Группы:  ' . (empty($found['groups']) ? '(нет)' : '') . "\n");
        foreach ($found['groups'] as $group) {
            $this->stdout("  - {$group}\n");
        }

        $roles = $ldap->rolesForGroups($found['groups']);
        $this->stdout('Роли по groupRoleMap: ' . (empty($roles) ? '(ни одна группа не подошла)' : implode(', ', $roles)) . "\n");

        if ($password !== null) {
            try {
                $ok = $ldap->authenticate($username, $password) !== null;
            } catch (LdapException $e) {
                $this->stderr('ОШИБКА проверки пароля: ' . $e->getMessage() . "\n");

                return ExitCode::UNSPECIFIED_ERROR;
            }
            $this->stdout('Пароль: ' . ($ok ? "верный\n" : "НЕВЕРНЫЙ\n"));

            return $ok ? ExitCode::OK : ExitCode::DATAERR;
        }

        return ExitCode::OK;
    }
}
