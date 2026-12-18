<?php

declare(strict_types=1);

// Параметры клиники поверх common/config/params.php основы.
return [
    // кабинет мед.администратора переведён и на английский (словари medadmin, app)
    'languages' => [
        'uk-UA' => 'Українська',
        'ru-RU' => 'Русский',
        'en-US' => 'English',
    ],
    // тексты кабинета в БД без кода — из словаря кабинета
    'tr.category' => 'medadmin',
    // приложение для модулей (таблицы, права, экраны — AppModule::bySide)
    'app.side' => 'clinic',
    // модуль «Обновление»: релизы GitHub Actions этого репозитория, набор клиники
    'update.repo' => 'ClanfavoriteLisod/medportal_all',
    'update.set' => 'medportal-install',
    // режим обслуживания: из локальной сети клиники сайт открыт (spec/BACKUP-UPDATE.md, 1.3); на сервере можно перекрыть в params-local.php
    'maintenance.allow_ips' => ['192.168.20.*'],
    // пакет documents: журнал пациента, папка в хранилище, портал, SMS; команды порталу о документах
    'documents.hooks' => \common\components\document\ClinicDocumentHooks::class,
    'documents.publisher' => \common\components\document\ClinicDocumentPublisher::class,
    'portal_intake.hooks' => \common\components\intake\ClinicIntakeHooks::class,
    'mis.hooks' => \common\components\mis\ClinicMisHooks::class,
    // пакет tasks: пациент задачи на страницах backend — по MOID
    'tasks.patients' => \common\components\patient\PatientMoid::class,
];
