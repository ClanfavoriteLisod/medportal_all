<?php

declare(strict_types=1);

// Дополнения приложения к основе: common/config/project.php (у каждого приложения свой).
// Без него (основа сама по себе, tools/apps/empty) — только компоненты основы: LDAP и почта из backend, настройки, защита входа, название, «Смотреть как».
$project = is_file(__DIR__ . '/project.php') ? require __DIR__ . '/project.php' : [
    'bootstrap' => ['ldapConfig', 'mailConfig', 'loginThrottle', 'appName', 'viewAs'],
    'components' => [
        'ldapConfig' => ['class' => \common\components\ldap\LdapConfig::class],
        'mailConfig' => ['class' => \common\components\mail\MailConfig::class],
        'settings' => ['class' => \common\components\settings\SettingsService::class],
        'loginThrottle' => ['class' => \common\components\security\LoginThrottle::class],
        'appName' => ['class' => \common\components\settings\AppName::class],
        'viewAs' => ['class' => \common\components\rbac\ViewAs::class],
    ],
];

return [
    'name' => 'Yii2 Core',
    // На этом языке буквально написан текст в коде — Yii::t('app', 'Сохранить') с ним же как ключом.
    'sourceLanguage' => 'ru-RU',
    // Язык интерфейса по умолчанию; у вошедшего пользователя — из профиля (User::applyStoredLanguage()).
    'language' => 'uk-UA',
    'aliases' => [
        '@bower' => '@vendor/bower-asset',
        '@npm'   => '@vendor/npm-asset',
    ],
    'vendorPath' => dirname(dirname(__DIR__)) . '/vendor',
    'bootstrap' => $project['bootstrap'],
    'components' => [
        ...$project['components'],
        'cache' => [
            'class' => \yii\caching\FileCache::class,
        ],
        // Общий кеш всех приложений проекта (backend, frontend, console, воркеры — один каталог @core-runtime/cache):
        // схема БД и RBAC. Правка прав в backend или миграция в консоли сразу видны всем (у 'cache' каталог у каждого приложения свой).
        // Виды: сначала файл приложения, затем основы (@core-pkg). Так контроллер основы находит свои виды, когда основа в пакете,
        // а приложение может заменить любой вид основы своим файлом по тому же пути (и частичный вид, вызванный из вида основы).
        'view' => [
            'theme' => [
                'pathMap' => [
                    '@backend/views' => ['@backend/views', '@core-pkg/backend/views'],
                    '@frontend/views' => ['@frontend/views', '@core-pkg/frontend/views'],
                    '@core-pkg/backend/views' => ['@backend/views', '@core-pkg/backend/views'],
                    '@core-pkg/frontend/views' => ['@frontend/views', '@core-pkg/frontend/views'],
                ],
            ],
        ],
        'sharedCache' => [
            'class' => \yii\caching\FileCache::class,
            'cachePath' => '@core-runtime/cache',
            'dirMode' => 0775,
            'fileMode' => 0664,
        ],
        // схема таблиц — из кеша (без кеша каждая модель — 3 запроса к information_schema на запрос страницы);
        // сбрасывается миграциями (console MigrateController) и восстановлением из копии
        'db' => [
            'enableSchemaCache' => true,
            'schemaCacheDuration' => 86400,
            'schemaCache' => 'sharedCache',
        ],
        // RBAC в БД. Таблицы: php yii migrate --migrationPath=@yii/rbac/migrations
        // Роли, права и вложенность — из кеша (без него каждая проверка права — несколько запросов); правки через authManager сбрасывают его сами
        'authManager' => [
            'class' => \common\components\rbac\ViewAsAuthManager::class,
            'cache' => 'sharedCache',
        ],
        'i18n' => [
            'translations' => [
                ...($project['components']['i18n']['translations'] ?? []),
                // Один общий словарь 'app' и для backend, и для frontend.
                // Нет перевода для строки — Yii молча покажет сам исходный (русский) текст.
                'app*' => [
                    'class' => \yii\i18n\PhpMessageSource::class,
                    'basePath' => '@core-pkg/common/messages',
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => [
                        'app' => 'app.php',
                    ],
                ],
            ],
        ],
    ],
];
