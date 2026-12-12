<?php

declare(strict_types=1);

/**
 * Проект «clinic»: что приложение добавляет к основе (medportal/core и пакеты). Без этого файла основа берёт только свои компоненты;
 * читает его common/config/main.php (переменная $project).
 * Ключи S3 — в common/config/storage-local.php (не в git). Подключения к МИС хранятся в БД (backend → Система → Подразделения).
 */
$storage = require __DIR__ . '/storage.php';
if (is_file(__DIR__ . '/storage-local.php')) {
    $storage = array_merge($storage, require __DIR__ . '/storage-local.php');
}

return [
    // компоненты, которым нужно подписаться на события при старте приложения (защита входа и т.п.)
    'bootstrap' => ['ldapConfig', 'mailConfig', 'loginThrottle', 'appName', 'viewAs', 'clinicLoginRedirect', 'staffContactSync', \common\components\workplace\WorkplaceRoutes::class, \common\components\sync\PortalModuleSync::class],
    'components' => array_merge($storage, [
        'settings' => [
            'class' => \common\components\settings\SettingsService::class,
            'project' => 'clinic',
            // изменение настройки портала ставит передачу настроек порталу в очередь; выбран другой вариант документа (шаблона) — обновить его копии
            'on settingChanged' => static function (\common\components\settings\SettingChangedEvent $e): void {
                \common\components\sync\PortalPublisher::settingsChanged($e->setting);
                if (class_exists(\common\components\handout\tpl\Tpl::class)) {
                    \common\components\handout\tpl\Tpl::settingChanged($e->setting);
                }
            },
        ],
        'loginThrottle' => ['class' => \common\components\security\LoginThrottle::class],
        'appName' => ['class' => \common\components\settings\AppName::class],
        'viewAs' => ['class' => \common\components\rbac\ViewAs::class],
        // переводы: общий словарь ядра 'app', словарь кабинета 'medadmin' (ключ — русский текст, значение — перевод)
        // и словарь 'portal' — всё, что видит пациент (портал, письма, SMS): uk-UA, en-US; русский — сам ключ
        'i18n' => [
            'translations' => [
                'app*' => [
                    'class' => \yii\i18n\PhpMessageSource::class,
                    'basePath' => '@common/messages',
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => ['app' => 'app.php'],
                ],
                'medadmin*' => [
                    'class' => \yii\i18n\PhpMessageSource::class,
                    'basePath' => '@common/messages',
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => ['medadmin' => 'medadmin.php'],
                ],
                'portal*' => [
                    'class' => \yii\i18n\PhpMessageSource::class,
                    'basePath' => '@vendor/medportal/common/common/messages', // словарь пациента — пакет medportal/common
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => ['portal' => 'portal.php'],
                ],
            ],
        ],
        'clinicLoginRedirect' => ['class' => \common\components\security\ClinicLoginRedirect::class],
        'staffContactSync' => ['class' => \common\components\notify\StaffContactSync::class],
        'ldapConfig' => ['class' => \common\components\ldap\LdapConfig::class],
        'workerHooks' => ['class' => \common\components\worker\ClinicWorkerHooks::class],
        'storageHooks' => ['class' => \common\components\storage\ClinicStorageHooks::class],
        'viewScriptHooks' => ['class' => \common\components\web\ScriptI18nHooks::class], // переводы pt()/mt() для JS
        'portalLinkHooks' => ['class' => \common\components\sync\ClinicLinkHooks::class], // связь с порталом: контакты администраторов, пациенты без кабинета
        'tplHooks' => ['class' => \common\components\handout\ClinicTplHooks::class], // конструктор документов: логотип и лист клиники
        'mailConfig' => ['class' => \common\components\mail\MailConfig::class],
    ]),
];
