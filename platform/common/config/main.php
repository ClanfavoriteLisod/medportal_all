<?php

declare(strict_types=1);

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
    'components' => [
        'cache' => [
            'class' => \yii\caching\FileCache::class,
        ],
        // RBAC в БД. Таблицы: php yii migrate --migrationPath=@yii/rbac/migrations
        'authManager' => [
            'class' => \yii\rbac\DbManager::class,
        ],
        'i18n' => [
            'translations' => [
                // Один общий словарь 'app' и для backend, и для frontend.
                // Нет перевода для строки — Yii молча покажет сам исходный (русский) текст.
                'app*' => [
                    'class' => \yii\i18n\PhpMessageSource::class,
                    'basePath' => '@common/messages',
                    'sourceLanguage' => 'ru-RU',
                    'fileMap' => [
                        'app' => 'app.php',
                    ],
                ],
            ],
        ],
    ],
];
