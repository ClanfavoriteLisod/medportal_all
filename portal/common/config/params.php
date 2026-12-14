<?php

declare(strict_types=1);

// Параметры: основа по умолчанию (medportal/core: config/params-common.php) + приложение (app-params.php рядом); сервер — params-local.php.
$params = require dirname(__DIR__, 2) . '/vendor/medportal/core/config/params-common.php';

return is_file(__DIR__ . '/app-params.php') ? array_replace($params, (array) require __DIR__ . '/app-params.php') : $params;
