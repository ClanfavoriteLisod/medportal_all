<?php

declare(strict_types=1);

/**
 * Локальный запуск приложения одним адресом, как на сервере (корневой .htaccess): /admin/… — backend, остальное — frontend.
 *
 *   cd clinic && php -S 127.0.0.1:8080 ../tools/dev-router.php      (портал: cd portal, другой порт)
 *
 * Встроенный сервер PHP — только для разработки. Файлы из web/ отдаются как есть, остальное — index.php нужной части.
 */
$root = getcwd();
$uri = urldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));
if (str_contains($uri, '..')) {
    http_response_code(400);
    return true;
}
[$part, $base, $path] = preg_match('#^/admin(/.*)?$#', $uri, $m)
    ? ['backend', '/admin', $m[1] ?? '/']
    : ['frontend', '', $uri];
$web = $root . '/' . $part . '/web';
if (!is_file($web . '/index.php')) {
    http_response_code(500);
    echo "Нет $part/web/index.php: выполните php init (./tools/ide-setup.sh).";
    return true;
}
$file = $web . $path;
if ($path !== '/' && is_file($file) && !str_ends_with($file, '.php')) {
    $types = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'ico' => 'image/x-icon', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'map' => 'application/json', 'json' => 'application/json', 'txt' => 'text/plain', 'html' => 'text/html', 'webp' => 'image/webp'];
    header('Content-Type: ' . ($types[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? (mime_content_type($file) ?: 'application/octet-stream')));
    header('Content-Length: ' . filesize($file));
    readfile($file);
    return true;
}
if ($uri === '/sso-failed.php' && is_file($root . '/sso-failed.php')) {
    require $root . '/sso-failed.php';
    return true;
}
$_SERVER['SCRIPT_FILENAME'] = $web . '/index.php';
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = $base . '/index.php';
$_SERVER['DOCUMENT_ROOT'] = $web;
chdir($web);
require $web . '/index.php';
return true;
