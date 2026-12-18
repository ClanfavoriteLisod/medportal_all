<?php
/**
 * Разбор PHP-файлов для tools/class-check.php и tools/ns-move.php (spec/NAMESPACES.md, раздел 4): пространство имён, use,
 * объявленные классы и все места, где стоит имя класса (с номерами токенов — для замены).
 */

declare(strict_types=1);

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
 * refs: [полное имя, строка, вид (code|use|use-group|string), первый токен, токен после, как написано, псевдоним use]
 */
function parseFile(string $file, ?string $code = null): array
{
    $code ??= (string) file_get_contents($file);
    $t = token_get_all($code);
    $n = count($t);
    $ns = '';
    $uses = [];
    $declared = [];
    $refs = [];
    $guarded = [];
    $depth = 0;
    $classDepth = null;
    $nsIdx = null;
    $lastUse = null;
    $declIdx = [];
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
    $add = static function (string $name, int $line, int $from = -1, int $to = -1) use (&$refs, $resolve): void {
        if ($name === '' || in_array(strtolower($name), BUILTIN_TYPES, true)) {
            return;
        }
        $refs[] = [$resolve($name), $line, 'code', $from, $to, $name];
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
                        $nsIdx = $j;
                        $uses = [];
                    }
                }
                break;
            case T_USE:
                if ($classDepth !== null && $depth === $classDepth) { // use трейта внутри класса
                    $j = $i + 1;
                    while (true) {
                        $j = nextSig($t, $j);
                        $s0 = $j;
                        [$name, $j] = nameAt($t, $j);
                        $add($name, $line, $s0, $j);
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
                $useStart = $i;
                while ($j < $n) {
                    $j = nextSig($t, $j);
                    $s0 = $j;
                    [$name, $j] = nameAt($t, $j);
                    $e0 = $j;
                    $j = nextSig($t, $j);
                    if (($t[$j] ?? null) === '{') { // use A\{B, C as D}
                        $prefix = rtrim(ltrim($name, '\\'), '\\');
                        $j++;
                        while ($j < $n && $t[$j] !== '}') {
                            $j = nextSig($t, $j);
                            $s0 = $j;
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
                                $refs[] = [$prefix . '\\' . $sub, $line, 'use-group', $s0, $j, $sub];
                            }
                            if ($t[$j] === ',') {
                                $j++;
                            }
                        }
                        $j++;
                    } else {
                        $full = ltrim($name, '\\');
                        $alias = substr($full, (int) strrpos('\\' . $full, '\\'));
                        $hasAlias = false;
                        if (is_array($t[$j]) && $t[$j][0] === T_AS) {
                            $j = nextSig($t, $j + 1);
                            $alias = $t[$j][1];
                            $hasAlias = true;
                            $j = nextSig($t, $j + 1);
                        }
                        if ($full !== '') {
                            $uses[strtolower($alias)] = $full;
                            $refs[] = [$full, $line, 'use', $s0, $e0, $name, $hasAlias ? $alias : null];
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
                $lastUse = $j + 1; // после «;» последнего use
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
                    $declIdx[] = $j;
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
                    $s0 = $j;
                    [$name, $j] = nameAt($t, $j);
                    $add($name, $line, $s0, $j);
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
                        $s0 = $j;
                        [$name, $j] = nameAt($t, $j);
                        $add($name, $line, $s0, $j);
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
                    [$name, $e] = nameAt($t, $s);
                    $add($name, $line, $s, $e);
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
                            $add($name, $x[2], $j, $e);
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
                        $s0 = $j;
                        [$name, $j] = nameAt($t, $j);
                        $add($name, $line, $s0, $j);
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
                            $refs[] = [$m[1], $line, 'string', $i, $i + 1, $text];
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

    return ['declared' => $declared, 'declIdx' => $declIdx, 'refs' => $refs, 'guarded' => $guarded, 'tokens' => $t, 'ns' => $ns,
        'nsIdx' => $nsIdx, 'lastUse' => $lastUse, 'uses' => $uses];
}

