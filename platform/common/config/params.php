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
];

return is_file(__DIR__ . '/app-params.php') ? array_replace($params, (array) require __DIR__ . '/app-params.php') : $params;
