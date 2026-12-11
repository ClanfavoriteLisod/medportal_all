<?php

declare(strict_types=1);

/**
 * Общие параметры основы. Приложение дополняет и перекрывает их в common/config/app-params.php (если файл есть),
 * сервер — в params-local.php.
 *
 * languages   — языки интерфейса сотрудника (код локали => подпись в переключателе), User::availableLanguages();
 * tr.category — словарь по умолчанию для Tr::out() (тексты из БД без кода).
 * app.side    — какое это приложение (`clinic`, `portal`…): модули по нему выбирают свои таблицы, права и экраны (AppModule::bySide).
 */
$params = [
    'languages' => [
        'uk-UA' => 'Українська',
        'ru-RU' => 'Русский',
    ],
    'tr.category' => 'app',
    'app.side' => '',
    // откуда модуль «Обновление» берёт версии (spec/BACKUP-UPDATE.md, 3.1). Задаётся в коде приложения (файлы принадлежат root),
    // а не в базе: служба от root скачивает и ставит набор только отсюда. Ключ на чтение — в backend (секрет update.token).
    'update.provider' => 'github',               // github | gitea
    'update.api' => 'https://api.github.com',    // gitea: https://gitea.local/api/v1
    'update.repo' => '',                         // владелец/репозиторий
    'update.set' => '',                          // имя набора в релизе (без .zip)
];

return is_file(__DIR__ . '/app-params.php') ? array_replace($params, (array) require __DIR__ . '/app-params.php') : $params;
