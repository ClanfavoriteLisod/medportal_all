<?php

declare(strict_types=1);

/**
 * Проект «patient-portal»: что приложение добавляет к основе (medportal/core и пакеты). Без этого файла основа берёт только свои компоненты;
 * читает его common/config/main.php (переменная $project).
 * Ключи S3 — в common/config/storage-local.php (не в git). Подключения к МИС хранятся в БД (backend → Система → Подразделения).
 */
$storage = require __DIR__ . '/storage.php';
if (is_file(__DIR__ . '/storage-local.php')) {
    $storage = array_merge($storage, require __DIR__ . '/storage-local.php');
}

return [
    // компоненты, которым нужно подписаться на события при старте приложения (защита входа и т.п.)
    // mailConfig — первым (модуль основы «Почта»; на портале выключен по умолчанию — modules-off.php). Входа сотрудников через каталог
    // на портале нет: пакет medportal/ldap не ставится.
    'bootstrap' => ['mailConfig', 'loginThrottle', 'appName', 'viewAs', 'portalErrorPage', 'portalLanguage', 'noIndex'],
    'components' => array_merge($storage, [
        'viewScriptHooks' => ['class' => \Medportal\Common\Web\ScriptI18nHooks::class], // переводы pt()/mt() для JS
        'portalLinkHooks' => ['class' => \common\components\sync\PortalApplyHooks::class], // команды клиники применяет CommandApplier
        'settings' => [
            'class' => \Medportal\Core\Settings\SettingsService::class,
            'project' => 'portal',
        ],
        'mailConfig' => ['class' => \Medportal\Core\Mail\MailConfig::class],
        'loginThrottle' => ['class' => \Medportal\Core\Security\LoginThrottle::class],
        'noIndex' => ['class' => \common\components\web\NoIndex::class], // поисковикам: не индексировать (X-Robots-Tag)
        'appName' => ['class' => \Medportal\Core\Settings\AppName::class],
        'viewAs' => ['class' => \Medportal\Core\Rbac\ViewAs::class],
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
        'portalErrorPage' => ['class' => \common\components\portal\PortalErrorPage::class],
        'portalLanguage' => ['class' => \common\components\portal\PortalLanguage::class],
    ]),
];
