<?php
/**
 * Скрипт сервера в DMZ: отдаёт архив «Выгрузки для описания» по подписанной ссылке medportal (spec/STUDY-EXPORT.md).
 *
 *   https://dmz.example.com/get.php?f=<имя архива>&h=<HMAC-SHA256(имя, ключ)>
 *
 * Установка (сервер DMZ, PHP 7.4+, веб-сервер): положить этот файл в каталог сайта, рядом — get-config.php:
 *     <?php return ['dir' => '/srv/ftp/export', 'secret' => 'та же строка, что «Ключ подписи ссылок» модуля «Выгрузка для описания» в backend medportal'];
 * dir — папка, куда medportal кладёт архивы по FTP (папка хранилища). Сам архив не открывается в браузере: только скачивание.
 * Неверная подпись, недопустимое имя или нет файла — 404 (что именно — не сообщается). Удаляет архивы по сроку сам medportal (по FTP).
 */
declare(strict_types=1);

$cfg = require __DIR__ . '/get-config.php';
$name = (string) ($_GET['f'] ?? '');
$sig = (string) ($_GET['h'] ?? '');

function notFound(): void
{
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Файл не найден или срок хранения истёк.\n";
    exit;
}

if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,127}$/', $name) !== 1 || str_contains($name, '..') || !preg_match('/\.(zip|7z)$/', $name)
    || $sig === '' || (string) ($cfg['secret'] ?? '') === '' || !hash_equals(hash_hmac('sha256', $name, (string) $cfg['secret']), $sig)) {
    notFound();
}
$path = rtrim((string) $cfg['dir'], '/') . '/' . $name;
if (!is_file($path)) {
    notFound();
}

header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . (string) filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
while (ob_get_level() > 0) {
    ob_end_clean();
}
readfile($path);
