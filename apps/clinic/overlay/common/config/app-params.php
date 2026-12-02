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
];
