<?php

/**
 * Общая цель ErrorDocument 401 для обоих Location ("/site/sso" и
 * "/admin/site/sso") — Apache подставляет в REDIRECT_URL исходный адрес,
 * который не прошёл проверку, по нему решаем, в frontend или в backend
 * редиректить на "форму без автовхода" (login-manual).
 *
 * Явный запрет кэширования ОБЯЗАТЕЛЕН: браузеры могут закэшировать 302
 * (в отличие от 401), и тогда один неудачный заход (например, без
 * билета) "залипнет" и будет подменять собой все последующие попытки —
 * даже с валидным билетом, потому что браузер вообще перестанет слать
 * запрос на сервер для этого URL, будет редиректить локально из кэша.
 *
 * Положить в web-корень сайта (рядом с .htaccess) как sso-failed.php.
 */

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

$original = $_SERVER['REDIRECT_URL'] ?? '';

$target = str_starts_with($original, '/admin/')
    ? '/admin/site/login-manual'
    : '/site/login-manual';

header('Location: ' . $target, true, 302);
