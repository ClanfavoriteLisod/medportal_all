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

const OURS = ['common', 'backend', 'frontend', 'console', 'Medportal'];
const BUILTIN_TYPES = ['int', 'float', 'string', 'bool', 'array', 'callable', 'iterable', 'object', 'mixed', 'void', 'null', 'never',
    'false', 'true', 'self', 'static', 'parent', 'resource', 'integer', 'boolean', 'double'];

/** Пакеты приложения с зависимостями (require из composer.json, по цепочке). */
function packagesOf(string $root, string $app): array
{
    $todo = array_keys((array) (json_decode((string) @file_get_contents("$root/$app/composer.json"), true)['require'] ?? []));
    $seen = [];
    while ($todo) {
        $name = array_shift($todo);
        if (!str_starts_with($name, 'medportal/') || isset($seen[$name])) {
            continue;
        }
        $dir = "$root/vendor/medportal/" . substr($name, 10);
        if (!is_dir($dir)) {
            continue;
        }
        $seen[$name] = $dir;
        $todo = array_merge($todo, array_keys((array) (json_decode((string) @file_get_contents("$dir/composer.json"), true)['require'] ?? [])));
    }

    return array_values($seen);
}

/** @return string[] PHP-файлы каталога (без vendor/, tests/, runtime/, web/assets/, node_modules/) */
function phpFiles(string $dir): array
{
    $out = [];
    $it = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $f) => !($f->isDir() && (in_array($f->getFilename(), ['vendor', 'tests', 'runtime', 'node_modules', '.git'], true)
            || ($f->getFilename() === 'assets' && basename($f->getPath()) === 'web')))
    ));
    foreach ($it as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), '.php')) {
            $out[] = $f->getPathname();
        }
    }
    sort($out);

    return $out;
}

/** Имя из токенов, начиная с $i: T_STRING / T_NAME_* (вместе с ведущей \). Возвращает [имя, следующий индекс]. */
function nameAt(array $t, int $i): array
{
    $name = '';
    $n = count($t);
    for (; $i < $n; $i++) {
        $tok = $t[$i];
        if (is_array($tok) && in_array($tok[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE, T_NS_SEPARATOR], true)) {
            $name .= $tok[1];
            continue;
        }
        break;
    }

    return [$name, $i];
}

function nextSig(array $t, int $i): int
{
    $n = count($t);
    for (; $i < $n; $i++) {
        if (!(is_array($t[$i]) && in_array($t[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
            return $i;
        }
    }

    return $n;
}

function prevSig(array $t, int $i): int
{
    for (; $i >= 0; $i--) {
        if (!(is_array($t[$i]) && in_array($t[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true))) {
            return $i;
        }
    }

    return -1;
}

/**
 * Разбор файла: объявленные классы и ссылки.
 *
 * @return array{declared:string[], refs:array<int,array{0:string,1:int}>, guarded:array<string,bool>}
 */
function parseFile(string $file): array
{
    $code = (string) file_get_contents($file);
    $t = token_get_all($code);
    $n = count($t);
    $ns = '';
    $uses = [];
    $declared = [];
    $refs = [];
    $guarded = [];
    $depth = 0;
    $classDepth = null;
    $resolve = static function (string $name) use (&$ns, &$uses): string {
        if ($name === '' || $name[0] === '\\') {
            return ltrim($name, '\\');
        }
        if (str_starts_with($name, 'namespace\\')) {
            return ($ns !== '' ? $ns . '\\' : '') . substr($name, 10);
        }
        $first = strtolower(explode('\\', $name)[0]);
        if (isset($uses[$first])) {
            $rest = substr($name, strlen($first));

            return $uses[$first] . $rest;
        }

        return ($ns !== '' ? $ns . '\\' : '') . $name;
    };
    $add = static function (string $name, int $line) use (&$refs, $resolve): void {
        if ($name === '' || in_array(strtolower($name), BUILTIN_TYPES, true)) {
            return;
        }
        $refs[] = [$resolve($name), $line];
    };

    for ($i = 0; $i < $n; $i++) {
        $tok = $t[$i];
        if ($tok === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $depth++;
            continue;
        }
        if ($tok === '}') {
            $depth--;
            if ($classDepth !== null && $depth < $classDepth) {
                $classDepth = null;
            }
            continue;
        }
        if (!is_array($tok)) {
            continue;
        }
        [$id, $text, $line] = $tok;
        switch ($id) {
            case T_NAMESPACE:
                $j = nextSig($t, $i + 1);
                if (is_array($t[$j]) && $t[$j][0] !== T_NS_SEPARATOR) {
                    [$name] = nameAt($t, $j);
                    if ($name !== '' && !str_starts_with($name, 'namespace')) {
                        $ns = $name;
                        $uses = [];
                    }
                }
                break;
            case T_USE:
                if ($classDepth !== null && $depth === $classDepth) { // use трейта внутри класса
                    $j = $i + 1;
                    while (true) {
                        $j = nextSig($t, $j);
                        [$name, $j] = nameAt($t, $j);
                        $add($name, $line);
                        $j = nextSig($t, $j);
                        if (($t[$j] ?? null) !== ',') {
                            break;
                        }
                        $j++;
                    }
                    break;
                }
                if ($depth > 0) { // замыкание function () use ($x)
                    break;
                }
                $j = nextSig($t, $i + 1);
                if (is_array($t[$j]) && in_array($t[$j][0], [T_FUNCTION, T_CONST], true)) {
                    break;
                }
                while ($j < $n) {
                    $j = nextSig($t, $j);
                    [$name, $j] = nameAt($t, $j);
                    $j = nextSig($t, $j);
                    if (($t[$j] ?? null) === '{') { // use A\{B, C as D}
                        $prefix = rtrim(ltrim($name, '\\'), '\\');
                        $j++;
                        while ($j < $n && $t[$j] !== '}') {
                            $j = nextSig($t, $j);
                            [$sub, $j] = nameAt($t, $j);
                            $j = nextSig($t, $j);
                            $alias = substr($sub, (int) strrpos('\\' . $sub, '\\'));
                            if (is_array($t[$j]) && $t[$j][0] === T_AS) {
                                $j = nextSig($t, $j + 1);
                                $alias = $t[$j][1];
                                $j = nextSig($t, $j + 1);
                            }
                            if ($sub !== '') {
                                $uses[strtolower($alias)] = $prefix . '\\' . $sub;
                                $refs[] = [$prefix . '\\' . $sub, $line, 'use'];
                            }
                            if ($t[$j] === ',') {
                                $j++;
                            }
                        }
                        $j++;
                    } else {
                        $full = ltrim($name, '\\');
                        $alias = substr($full, (int) strrpos('\\' . $full, '\\'));
                        if (is_array($t[$j]) && $t[$j][0] === T_AS) {
                            $j = nextSig($t, $j + 1);
                            $alias = $t[$j][1];
                            $j = nextSig($t, $j + 1);
                        }
                        if ($full !== '') {
                            $uses[strtolower($alias)] = $full;
                            $refs[] = [$full, $line, 'use'];
                        }
                    }
                    $j = nextSig($t, $j);
                    if (($t[$j] ?? null) === ',') {
                        $j++;
                        continue;
                    }
                    break;
                }
                $i = $j;
                break;
            case T_CLASS:
            case T_INTERFACE:
            case T_TRAIT:
            case T_ENUM:
                $p = prevSig($t, $i - 1);
                if ($p >= 0 && is_array($t[$p]) && $t[$p][0] === T_DOUBLE_COLON) { // X::class
                    break;
                }
                $j = nextSig($t, $i + 1);
                if (is_array($t[$j]) && $t[$j][0] === T_STRING) {
                    $declared[] = ($ns !== '' ? $ns . '\\' : '') . $t[$j][1];
                }
                $classDepth = $depth + 1;
                break;
            case T_NEW:
            case T_EXTENDS:
            case T_IMPLEMENTS:
            case T_INSTANCEOF:
                $j = $i + 1;
                while (true) {
                    $j = nextSig($t, $j);
                    [$name, $j] = nameAt($t, $j);
                    $add($name, $line);
                    $j = nextSig($t, $j);
                    if ($id === T_IMPLEMENTS || ($id === T_EXTENDS && ($t[$j] ?? null) === ',')) {
                        if (($t[$j] ?? null) === ',') {
                            $j++;
                            continue;
                        }
                    }
                    break;
                }
                break;
            case T_CATCH:
                $j = nextSig($t, $i + 1);
                if (($t[$j] ?? null) === '(') {
                    $j++;
                    while (true) {
                        $j = nextSig($t, $j);
                        [$name, $j] = nameAt($t, $j);
                        $add($name, $line);
                        $j = nextSig($t, $j);
                        if (($t[$j] ?? null) === '|') {
                            $j++;
                            continue;
                        }
                        break;
                    }
                }
                break;
            case T_DOUBLE_COLON:
                $p = prevSig($t, $i - 1);
                if ($p >= 0 && is_array($t[$p]) && in_array($t[$p][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE], true)) {
                    $s = $p;
                    while ($s > 0 && is_array($t[$s - 1]) && in_array($t[$s - 1][0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                        $s--;
                    }
                    [$name] = nameAt($t, $s);
                    $add($name, $line);
                }
                break;
            case T_FUNCTION:
            case T_FN:
                // типы параметров и результата
                $j = nextSig($t, $i + 1);
                if (($t[$j] ?? null) === '&') {
                    $j = nextSig($t, $j + 1);
                }
                if (is_array($t[$j]) && $t[$j][0] === T_STRING) {
                    $j = nextSig($t, $j + 1);
                }
                if (($t[$j] ?? null) !== '(') {
                    break;
                }
                $level = 0;
                for (; $j < $n; $j++) {
                    $x = $t[$j];
                    if ($x === '(') {
                        $level++;
                    } elseif ($x === ')') {
                        $level--;
                        if ($level === 0) {
                            break;
                        }
                    } elseif ($level === 1 && is_array($x) && in_array($x[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                        $nx = nextSig($t, $j + 1);
                        $pv = prevSig($t, $j - 1);
                        $isType = (is_array($t[$nx]) && in_array($t[$nx][0], [T_VARIABLE, T_ELLIPSIS], true)) || in_array($t[$nx], ['|', '&'], true)
                            || (is_array($t[$nx]) && $t[$nx][0] === T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG);
                        $afterDefault = $pv >= 0 && $t[$pv] === '=';
                        if ($isType && !$afterDefault) {
                            [$name, $e] = nameAt($t, $j);
                            $add($name, $x[2]);
                            $j = $e - 1;
                        }
                    }
                }
                $j = nextSig($t, $j + 1);
                if (($t[$j] ?? null) === ':') {
                    $j++;
                    while (true) {
                        $j = nextSig($t, $j);
                        if (($t[$j] ?? null) === '?' || ($t[$j] ?? null) === '(' || ($t[$j] ?? null) === ')') {
                            $j++;
                            continue;
                        }
                        [$name, $j] = nameAt($t, $j);
                        $add($name, $line);
                        $j = nextSig($t, $j);
                        if (in_array($t[$j] ?? null, ['|', '&'], true)) {
                            $j++;
                            continue;
                        }
                        break;
                    }
                }
                break;
            case T_CONSTANT_ENCAPSED_STRING:
                // имя класса строкой ('common\\components\\X' в конфигах); с class_exists — защищённая ссылка
                $s = stripslashes(substr($text, 1, -1));
                if (preg_match('/^\\\\?((?:' . implode('|', OURS) . ')(?:\\\\[A-Za-z_][A-Za-z0-9_]*)+)$/', $s, $m)) {
                    $last = substr($m[1], (int) strrpos($m[1], '\\') + 1);
                    if (ctype_upper($last[0]) && substr_count($m[1], '\\') >= 1) {
                        $p = prevSig($t, $i - 1);
                        $pp = $p > 0 ? prevSig($t, $p - 1) : -1;
                        if ($p >= 0 && $t[$p] === '(' && $pp >= 0 && is_array($t[$pp]) && in_array(strtolower($t[$pp][1]), ['class_exists', 'interface_exists', 'trait_exists', 'enum_exists'], true)) {
                            $guarded[$m[1]] = true;
                        } else {
                            $refs[] = [$m[1], $line, 'string'];
                        }
                    }
                }
                break;
            case T_STRING:
                if (in_array(strtolower($text), ['class_exists', 'interface_exists', 'trait_exists', 'enum_exists'], true)) {
                    $j = nextSig($t, $i + 1);
                    if (($t[$j] ?? null) === '(') {
                        $j = nextSig($t, $j + 1);
                        [$name, $e] = nameAt($t, $j);
                        $e = nextSig($t, $e);
                        if ($name !== '' && is_array($t[$e]) && $t[$e][0] === T_DOUBLE_COLON) {
                            $guarded[$resolve($name)] = true;
                        }
                    }
                }
                break;
        }
    }

    return ['declared' => $declared, 'refs' => $refs, 'guarded' => $guarded];
}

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
            $found = $ours ? (isset($index[strtolower($class)]) || (($ref[2] ?? '') === 'use' && isset($spaces[strtolower($class)])))
                : (class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class));
            if ($found || isset($parsed[$f]['guarded'][$class]) || isset($ignore[$rel . '|' . $class])) {
                continue;
            }
            if (!$ours && ($ref[2] ?? '') === 'use' && !class_exists($class, false) && strpbrk($class, '\\') === false) {
                continue;
            }
            // функции и константы через use не отличить от классов только по use: «use» на функцию встречается редко — ловим только наши
            if (!$ours && ($ref[2] ?? '') === 'use') {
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
