<?php
/**
 * Проверка ссылок на классы (spec/NAMESPACES.md, 4.2): каждое имя класса в PHP-файлах приложения и пакетов medportal должно
 * находиться. Ловит то, что php -l не видит: класс перенесли или переименовали, а ссылка осталась (в т.ч. без use — из общего
 * пространства имён), опечатки в use, строки с именами классов в конфигах.
 *
 *   php tools/class-check.php            клиника (clinic/ + все пакеты) и портал (portal/ + его пакеты)
 *   php tools/class-check.php clinic     только клиника
 *   php tools/class-check.php -v         с числом проверенных файлов и ссылок
 *
 * Наши пространства (common\, backend\, frontend\, console\, Medportal\) сверяются с описью классов, собранной разбором файлов
 * (без автозагрузки: у клиники и портала одинаковые common\…); остальные (yii\, Symfony\ …) — автозагрузкой vendor/ и встроенными
 * классами PHP. Ссылки, заведомо защищённые class_exists/interface_exists в том же файле, не считаются ошибкой.
 * Код выхода 1 — есть ненайденные. Исключения — tools/class-check.ignore (строки «файл|имя класса», # — комментарий).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$verbose = in_array('-v', $args, true);
$only = array_values(array_filter($args, static fn ($a) => $a[0] !== '-'))[0] ?? null;

if (is_file("$root/vendor/autoload.php")) {
    require "$root/vendor/autoload.php";
}
if (!class_exists('Yii', false) && is_file("$root/vendor/yiisoft/yii2/Yii.php")) {
    require "$root/vendor/yiisoft/yii2/Yii.php"; // класс Yii подключается файлом, не автозагрузкой
}
// библиотек vendor/ нет (сборка в CI до composer install) — проверяем только наши классы
$thirdParty = class_exists('Yii', false);
if (!$thirdParty) {
    echo "внимание: нет vendor/ (composer install) — чужие классы (yii\\, Symfony\\ …) не проверяются, только наши\n";
}

require __DIR__ . '/lib/php-refs.php';

$sets = [
    'clinic' => ['dirs' => array_merge(["$root/clinic"], packagesOf($root, 'clinic')), 'check' => null],
    'portal' => ['dirs' => array_merge(["$root/portal"], packagesOf($root, 'portal')), 'check' => ["$root/portal"]],
];
$ignore = [];
foreach (is_file(__DIR__ . '/class-check.ignore') ? file(__DIR__ . '/class-check.ignore', FILE_IGNORE_NEW_LINES) : [] as $l) {
    $l = trim(explode('#', $l, 2)[0]);
    if ($l !== '' && str_contains($l, '|')) {
        [$f, $c] = array_map('trim', explode('|', $l, 2));
        $ignore[$f . '|' . ltrim($c, '\\')] = true;
    }
}

$parsed = [];
$errors = 0;
foreach ($sets as $app => $set) {
    if ($only !== null && $only !== $app) {
        continue;
    }
    $index = [];
    $spaces = []; // пространства имён (use Medportal\Tasks; → Tasks\Engine)
    $files = [];
    foreach ($set['dirs'] as $dir) {
        foreach (phpFiles($dir) as $f) {
            $parsed[$f] ??= parseFile($f);
            foreach ($parsed[$f]['declared'] as $c) {
                $index[strtolower($c)] = true;
                for ($k = strrpos($c, '\\'); $k !== false; $k = strrpos(substr($c, 0, $k), '\\')) {
                    $spaces[strtolower(substr($c, 0, $k))] = true;
                }
            }
            if ($set['check'] === null || array_filter($set['check'], static fn ($d) => str_starts_with($f, $d . '/'))) {
                $files[] = $f;
            }
        }
    }
    $count = 0;
    foreach ($files as $f) {
        $rel = substr($f, strlen($root) + 1);
        foreach ($parsed[$f]['refs'] as $ref) {
            [$class, $line] = $ref;
            $count++;
            $first = explode('\\', $class)[0];
            $ours = in_array($first, OURS, true);
            if (!$ours && !$thirdParty) {
                continue;
            }
            $found = $ours ? (isset($index[strtolower($class)]) || (str_starts_with((string) ($ref[2] ?? ''), 'use') && isset($spaces[strtolower($class)])))
                : (class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class));
            if ($found || isset($parsed[$f]['guarded'][$class]) || isset($ignore[$rel . '|' . $class])) {
                continue;
            }
            if (!$ours && str_starts_with((string) ($ref[2] ?? ''), 'use') && !class_exists($class, false) && strpbrk($class, '\\') === false) {
                continue;
            }
            // функции и константы через use не отличить от классов только по use: «use» на функцию встречается редко — ловим только наши
            if (!$ours && str_starts_with((string) ($ref[2] ?? ''), 'use')) {
                continue;
            }
            echo "$app: $rel:$line — нет класса $class\n";
            $errors++;
        }
    }
    if ($verbose) {
        echo "$app: файлов " . count($files) . ", ссылок $count, классов в описи " . count($index) . "\n";
    }
}
if ($errors > 0) {
    echo "ссылки на классы: ошибок $errors (исключения — tools/class-check.ignore)\n";
    exit(1);
}
echo "ссылки на классы: ошибок нет\n";
