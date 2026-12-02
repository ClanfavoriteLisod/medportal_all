<?php

declare(strict_types=1);

namespace common\components\ldap;

use common\components\rbac\AccessGroups;
use common\components\security\SystemSecret;
use common\modules\ModuleRegistry;
use Yii;
use yii\base\BootstrapInterface;
use yii\base\Component;

/**
 * Компонент `ldap` Core (LdapAuthenticator) собирается из настроек модуля «AD / LDAP» (spec/MODULES.md), Core не меняется.
 * Подключается как компонент `ldapConfig` + bootstrap первым (common/config/project.php приложения): подменяет определение `ldap` фабрикой.
 *
 *   ldap.source = db    — все параметры из настроек модуля, пароль служебной учётки — system_secret, groupRoleMap — «Группы доступа»;
 *                         секция `ldap` в файле конфигурации не используется.
 *   ldap.source = file  — как раньше: секция `ldap` файла (main-components.php), к её groupRoleMap добавляются группы доступа.
 *   модуль выключен     — вход только локальный (компонент с enabled = false).
 *
 * Ошибка в настройках (нет php-ldap, пустой сервер…) не ломает сайт: вход через домен выключается, причина — в журнале (категория ldap).
 */
class LdapConfig extends Component implements BootstrapInterface
{
    /** Пароль служебной учётки в system_secret. */
    public const SECRET = 'ldap.bind_password';

    /** @var array|null определение `ldap` из файла конфигурации, как оно было до подмены */
    private static ?array $file = null;
    private static bool $captured = false;

    /** Настройка модуля => свойство LdapAuthenticator. */
    public const MAP = [
        'ldap.enabled' => 'enabled',
        'ldap.host' => 'host',
        'ldap.port' => 'port',
        'ldap.start_tls' => 'startTls',
        'ldap.verify_certificate' => 'verifyCertificate',
        'ldap.ca_cert_file' => 'caCertFile',
        'ldap.base_dn' => 'baseDn',
        'ldap.bind_dn' => 'bindDn',
        'ldap.user_filter' => 'userFilter',
        'ldap.username_attribute' => 'usernameAttribute',
        'ldap.full_name_attribute' => 'fullNameAttribute',
        'ldap.group_attribute' => 'groupAttribute',
        'ldap.nested_groups' => 'nestedGroups',
        'ldap.auto_create' => 'autoCreate',
        'ldap.default_role' => 'defaultRole',
        'ldap.timeout' => 'timeout',
        'ldap.sso_enabled' => 'ssoEnabled',
        'ldap.sso_auto' => 'ssoAuto',
        'ldap.sso_server_variable' => 'ssoServerVariable',
    ];

    /** Свойства, у которых пустое значение означает null. */
    private const NULLABLE = ['port', 'caCertFile', 'bindDn', 'defaultRole'];

    public function bootstrap($app)
    {
        if ($app->has('ldap', true)) {
            Yii::warning('LDAP: компонент ldap создан раньше bootstrap ldapConfig — настройки из backend не применены.', 'ldap');

            return;
        }
        self::fileDefinition();
        $app->set('ldap', static fn () => self::create());
    }

    /**
     * Секция `ldap` файла конфигурации (до подмены); null — её нет.
     *
     * @return array|null
     */
    public static function fileDefinition(): ?array
    {
        if (!self::$captured) {
            $def = Yii::$app->getComponents(true)['ldap'] ?? null; // true — определения (false в Yii — только уже созданные объекты)
            if (is_string($def)) {
                $def = ['class' => $def];
            }
            self::$file = is_array($def) ? $def : null;
            self::$captured = true;
        }

        return self::$file;
    }

    /** Откуда берутся настройки: db | file. */
    public static function source(): string
    {
        try {
            return Yii::$app->settings->get('ldap.source') === 'db' ? 'db' : 'file';
        } catch (\Throwable $e) {
            return 'file'; // настройки модуля нет в этом приложении
        }
    }

    /** Компонент для приложения: по источнику настроек; при ошибке — выключенный. */
    public static function create(): LdapAuthenticator
    {
        try {
            if (!ModuleRegistry::isEnabled('ldap')) {
                return self::disabled();
            }
            if (self::source() === 'db') {
                return Yii::createObject(self::definitionFromSettings());
            }
            $def = self::fileDefinition();
            if ($def === null) {
                return self::disabled();
            }
            $def['class'] ??= LdapAuthenticator::class;
            $def['groupRoleMap'] = (array) ($def['groupRoleMap'] ?? []) + AccessGroups::directoryMap();

            return Yii::createObject($def);
        } catch (\Throwable $e) {
            Yii::error('LDAP: настройки не применены, вход через домен выключен: ' . $e->getMessage(), 'ldap');

            return self::disabled();
        }
    }

    /**
     * Определение компонента из настроек модуля (независимо от ldap.source — так его проверяет кнопка «Проверить»).
     *
     * @param bool $forceEnabled true — включить, даже если ldap.enabled выключено (проверка до включения)
     */
    public static function definitionFromSettings(bool $forceEnabled = false): array
    {
        $settings = Yii::$app->settings;
        $def = ['class' => LdapAuthenticator::class];
        foreach (self::MAP as $setting => $prop) {
            $value = $settings->get($setting);
            if (in_array($prop, self::NULLABLE, true) && ($value === '' || $value === 0 || $value === null)) {
                $value = null;
            }
            $def[$prop] = $value;
        }
        if ($forceEnabled) {
            $def['enabled'] = true;
        }
        $def['bindPassword'] = $def['bindDn'] !== null ? SystemSecret::get(self::SECRET) : null;
        $def['groupRoleMap'] = AccessGroups::directoryMap();

        return $def;
    }

    /** Компонент из настроек модуля для проверки в backend (исключения — наружу, их показывают как причину). */
    public static function buildForTest(): LdapAuthenticator
    {
        return Yii::createObject(self::definitionFromSettings(true));
    }

    private static function disabled(): LdapAuthenticator
    {
        return new LdapAuthenticator(['enabled' => false]);
    }
}
