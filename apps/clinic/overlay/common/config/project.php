<?php

declare(strict_types=1);

/**
 * Проект «clinic»: что он добавляет к настройкам ядра. Файл создаёт tools/patch-project.php,
 * читает его common/config/main.php (переменная $project).
 * Ключи S3 — в common/config/storage-local.php (не в git). Подключения к МИС хранятся в БД (backend → Система → Подразделения).
 */
$storage = require __DIR__ . '/storage.php';
if (is_file(__DIR__ . '/storage-local.php')) {
    $storage = array_merge($storage, require __DIR__ . '/storage-local.php');
}

return [
    // компоненты, которым нужно подписаться на события при старте приложения (защита входа и т.п.)
    'bootstrap' => ['ldapConfig', 'mailConfig', 'loginThrottle', 'appName', 'viewAs', 'clinicLoginRedirect', 'staffContactSync'],
    'components' => array_merge($storage, [
        'settings' => [
            'class' => \common\components\settings\SettingsService::class,
            'project' => 'clinic',
        ],
        'loginThrottle' => ['class' => \common\components\security\LoginThrottle::class],
        'appName' => ['class' => \common\components\settings\AppName::class],
        'viewAs' => ['class' => \common\components\rbac\ViewAs::class],
        // переводы: общий словарь ядра 'app', словарь кабинета 'medadmin' (ключ — русский текст, значение — перевод; тот же файл отдаёт SPA через API)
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
                    'basePath' => '@common/messages',
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => ['portal' => 'portal.php'],
                ],
            ],
        ],
        'clinicLoginRedirect' => ['class' => \common\components\security\ClinicLoginRedirect::class],
        'staffContactSync' => ['class' => \common\components\notify\StaffContactSync::class],
        'ldapConfig' => ['class' => \common\components\ldap\LdapConfig::class],
        'mailConfig' => ['class' => \common\components\mail\MailConfig::class],
    ]),
];
