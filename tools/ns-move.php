<?php
/**
 * Перенос классов пакета на своё пространство имён (spec/NAMESPACES.md, 4.1).
 *
 *   php tools/ns-move.php <пакет> [--dry]
 *
 * Таблица переноса — tools/ns-map/<пакет>.txt: строки «старое\Имя  Medportal\<Пакет>\…\НовоеИмя» (# — комментарий).
 * Что делает:
 *   1. переносит файл класса в src/ пакета по новому имени (git mv), меняет namespace и имя класса в объявлении;
 *   2. во всех PHP-файлах клиники, портала и пакетов: use, полные имена, имена строкой ('common\\…\\X'), ::class, имена
 *      в комментариях (полным именем) — на новые; где класс брался без use из общего пространства — дописывает use;
 *      в перенесённом файле — use для классов прежнего пространства, на которые он ссылался без use;
 *   3. composer.json пакета: psr-4 «Medportal\\<Пакет>\\» → src/; старые префиксы убираются, если под ними не осталось файлов.
 * С --dry — только что будет сделано. После — php tools/class-check.php и сборка.
 */

declare(strict_types=1);

require __DIR__ . '/lib/php-refs.php';

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$dry = in_array('--dry', $args, true);
$pkg = array_values(array_filter($args, static fn ($a) => $a[0] !== '-'))[0] ?? '';
$pkgDir = "$root/vendor/medportal/$pkg";
$mapFile = __DIR__ . "/ns-map/$pkg.txt";
if ($pkg === '' || !is_dir($pkgDir) || !is_file($mapFile)) {
    fwrite(STDERR, "php tools/ns-move.php <пакет> [--dry]; нужна таблица tools/ns-map/<пакет>.txt\n");
    exit(2);
}

/** @var array<string,string> $map старое (в нижнем регистре) => новое */
$map = [];
$orig = [];
foreach (file($mapFile, FILE_IGNORE_NEW_LINES) as $l) {
    $l = trim(explode('#', $l, 2)[0]);
    if ($l === '') {
        continue;
    }
    [$old, $new] = preg_split('/\s+/', $l) + [1 => ''];
    $old = ltrim($old, '\\');
    $new = ltrim($new, '\\');
    if ($new === '' || !str_starts_with($new, 'Medportal\\')) {
        fwrite(STDERR, "таблица: «{$l}» — нужно «старое новое», новое — Medportal\\…\n");
        exit(2);
    }
    $map[strtolower($old)] = $new;
    $orig[strtolower($old)] = $old;
}
$prefix = implode('\\', array_slice(explode('\\', array_values($map)[0]), 0, 2)); // Medportal\Пакет

$short = static fn (string $fq): string => substr($fq, (int) strrpos('\\' . $fq, '\\'));
$nsOf = static fn (string $fq): string => (string) substr($fq, 0, max(0, (int) strrpos($fq, '\\')));

// файлы
$files = [];
foreach (array_merge(["$root/clinic", "$root/portal"], glob("$root/vendor/medportal/*", GLOB_ONLYDIR)) as $dir) {
    foreach (phpFiles($dir) as $f) {
        $files[] = $f;
    }
}

// где лежат старые классы
$where = [];
foreach (phpFiles($pkgDir) as $f) {
    $p = parseFile($f);
    foreach ($p['declared'] as $k => $c) {
        if (isset($map[strtolower($c)])) {
            $where[strtolower($c)] = $f;
        }
    }
}
foreach ($map as $old => $new) {
    if (!isset($where[$old])) {
        fwrite(STDERR, "нет класса {$orig[$old]} в пакете $pkg\n");
        exit(1);
    }
}
$movedFiles = array_flip(array_map('realpath', $where));
$oldSpaces = [];
foreach ($orig as $o) {
    $oldSpaces[strtolower($nsOf($o))] = true;
}

/** Текст файла из токенов с заменами [from, to, текст] и вставками [idx, текст] (вставка — перед токеном idx). */
function rebuild(array $t, array $repl, array $ins): string
{
    $byFrom = [];
    foreach ($repl as [$from, $to, $text]) {
        $byFrom[$from] = [$to, $text];
    }
    $out = '';
    $n = count($t);
    for ($i = 0; $i < $n; $i++) {
        if (isset($ins[$i])) {
            $out .= $ins[$i];
        }
        if (isset($byFrom[$i])) {
            [$to, $text] = $byFrom[$i];
            $out .= $text;
            $i = $to - 1;
            continue;
        }
        $out .= is_array($t[$i]) ? $t[$i][1] : $t[$i];
    }
    if (isset($ins[$n])) {
        $out .= $ins[$n];
    }

    return $out;
}

$stat = ['files' => 0, 'refs' => 0, 'uses' => 0, 'strings' => 0, 'comments' => 0, 'moved' => 0];
$manual = [];
$writes = [];
foreach ($files as $f) {
    $rel = substr($f, strlen($root) + 1);
    $code = (string) file_get_contents($f);
    $p = parseFile($f, $code);
    $t = $p['tokens'];
    $isMoved = isset($movedFiles[realpath($f)]);
    $fileOldNs = $p['ns'];
    $declared = array_map('strtolower', $p['declared']);
    $newNs = $fileOldNs;
    if ($isMoved) {
        $newNs = $nsOf($map[$declared[0]]);
    }
    $repl = [];
    $addUse = []; // полное имя => true
    $haveUse = array_map('strtolower', $p['uses']);
    $changed = false;
    $renameShort = [];

    foreach ($p['refs'] as $r) {
        [$full, $line, $kind, $from, $to, $raw] = $r + [3 => -1, 4 => -1, 5 => '', 6 => null];
        $key = strtolower($full);
        $target = $map[$key] ?? null;
        if ($kind === 'use-group') {
            if ($target !== null) {
                $manual[] = "$rel:$line — групповой use {$full}: поправить вручную";
            }
            continue;
        }
        if ($kind === 'string') {
            if ($target !== null) {
                $quote = $raw[0];
                $body = substr($raw, 1, -1);
                $double = str_contains($body, '\\\\');
                $lead = str_starts_with(stripslashes($body), '\\') ? '\\' : '';
                $val = $lead . $target;
                $repl[] = [$from, $to, $quote . ($double || $quote === '"' ? str_replace('\\', '\\\\', $val) : $val) . $quote];
                $stat['strings']++;
                $changed = true;
            }
            continue;
        }
        if ($from < 0) {
            continue;
        }
        if ($kind === 'use') {
            if ($target !== null) {
                $alias = $r[6] ?? null;
                $repl[] = [$from, $to, $target];
                // псевдоним не задан и имя меняется — ссылки в файле пишутся старым коротким именем: оставим псевдоним старого имени нельзя,
                // поэтому меняем и ссылки (ниже) — запоминаем замену короткого имени
                if ($alias === null && strtolower($short($target)) !== strtolower($short($full))) {
                    $renameShort[$rel][strtolower($short($full))] = $short($target);
                }
                $stat['uses']++;
                $changed = true;
            }
            continue;
        }
        // ссылка в коде
        $unqualified = !str_contains($raw, '\\');
        if ($target !== null) {
            if ($raw[0] === '\\' || !$unqualified) {
                // полное или частичное имя — полным новым
                $repl[] = [$from, $to, '\\' . $target];
                $stat['refs']++;
                $changed = true;
            } elseif (isset($renameShort[$rel][strtolower($raw)])) {
                $repl[] = [$from, $to, $renameShort[$rel][strtolower($raw)]];
                $stat['refs']++;
                $changed = true;
            } elseif (!isset($p['uses'][strtolower($raw)])) {
                // без use — из того же пространства имён: нужен use (если файл не переезжает в то же новое пространство)
                if (strtolower($nsOf($target)) !== strtolower($newNs)) {
                    $addUse[$target] = true;
                }
                if (strtolower($short($target)) !== strtolower($raw)) {
                    $repl[] = [$from, $to, $short($target)];
                }
                $stat['refs']++;
                $changed = true;
            }
            continue;
        }
        // перенесённый файл: ссылки без use на классы прежнего пространства, которые остаются там
        if ($isMoved && $unqualified && !isset($p['uses'][strtolower($raw)]) && strtolower($nsOf($full)) === strtolower($fileOldNs)
            && !in_array(strtolower($full), $declared, true)) {
            $addUse[$full] = true;
            $changed = true;
        }
    }

    // объявление класса и namespace перенесённого файла
    if ($isMoved) {
        $new = $map[$declared[0]];
        if ($p['nsIdx'] !== null) {
            [$nsName, $nsEnd] = nameAt($t, $p['nsIdx']);
            $repl[] = [$p['nsIdx'], $nsEnd, $nsOf($new)];
        }
        if ($short($new) !== $t[$p['declIdx'][0]][1]) {
            $repl[] = [$p['declIdx'][0], $p['declIdx'][0] + 1, $short($new)];
        }
        $changed = true;
    }
    // use, которых не хватает
    $ins = [];
    $useLines = '';
    foreach (array_keys($addUse) as $fq) {
        if (in_array(strtolower($fq), $haveUse, true)) {
            continue;
        }
        if (isset($p['uses'][strtolower($short($fq))])) {
            $manual[] = "$rel — короткое имя " . $short($fq) . " уже занято другим use: добавить use $fq вручную";
            continue;
        }
        $useLines .= "use $fq;\n";
        $stat['uses']++;
    }
    if ($useLines !== '') {
        if ($p['lastUse'] !== null) {
            $ins[$p['lastUse']] = "\n" . rtrim($useLines, "\n");
        } elseif ($p['nsIdx'] !== null) {
            $j = $p['nsIdx'];
            while ($t[$j] !== ';') {
                $j++;
            }
            $ins[$j + 1] = "\n\n" . rtrim($useLines, "\n");
        } else {
            $manual[] = "$rel — нет namespace: добавить use вручную: " . trim(str_replace("\n", ' ', $useLines));
        }
    }
    if (!$changed && $useLines === '') {
        // имена в комментариях (полным именем)
        $text = $code;
    } else {
        $text = rebuild($t, $repl, $ins);
    }
    // комментарии и документация: полные имена
    $before = $text;
    foreach ($orig as $k => $o) {
        $text = (string) preg_replace('/(?<![A-Za-z0-9_\\\\])\\\\?' . preg_quote($o, '/') . '(?![A-Za-z0-9_])/', '\\\\' . str_replace('\\', '\\\\', $map[$k]), $text);
    }
    if ($text !== $before) {
        $stat['comments']++;
    }
    if ($text !== $code || $isMoved) {
        $stat['files']++;
        $writes[$f] = $text;
    }
}

// пути от места файла (__DIR__, __FILE__) после переноса указывают не туда
foreach ($where as $old => $f) {
    if (preg_match('/__DIR__|__FILE__/', (string) file_get_contents($f))) {
        $manual[] = substr($f, strlen($root) + 1) . ' — есть __DIR__/__FILE__: путь от нового места (src/…) проверить вручную';
    }
}

// перенос файлов
$moves = [];
foreach ($map as $old => $new) {
    $rest = substr($new, strlen($prefix) + 1);
    $moves[$where[$old]] = "$pkgDir/src/" . str_replace('\\', '/', $rest) . '.php';
    $stat['moved']++;
}

echo ($dry ? '[проверка] ' : '') . "пакет $pkg → $prefix\\: переносится классов {$stat['moved']}, меняется файлов {$stat['files']} (ссылок {$stat['refs']}, use {$stat['uses']}, строк {$stat['strings']}, файлов с комментариями {$stat['comments']})\n";
foreach ($moves as $from => $to) {
    echo '  ' . substr($from, strlen($root) + 1) . ' → ' . substr($to, strlen($root) + 1) . "\n";
}
foreach ($writes as $f => $_) {
    echo '  правка ' . substr($f, strlen($root) + 1) . "\n";
}
foreach ($manual as $m) {
    echo "  ВРУЧНУЮ: $m\n";
}
if ($dry) {
    exit(0);
}

foreach ($writes as $f => $text) {
    file_put_contents($f, $text);
}
foreach ($moves as $from => $to) {
    @mkdir(dirname($to), 0775, true);
    $cmd = 'git -C ' . escapeshellarg($pkgDir) . ' mv ' . escapeshellarg(substr($from, strlen($pkgDir) + 1)) . ' ' . escapeshellarg(substr($to, strlen($pkgDir) + 1));
    exec($cmd, $o, $rc);
    if ($rc !== 0) {
        rename($from, $to);
    }
    // пустые папки после переноса
    for ($d = dirname($from); $d !== $pkgDir && is_dir($d) && count(scandir($d)) === 2; $d = dirname($d)) {
        rmdir($d);
    }
}
// composer.json пакета
$cj = json_decode((string) file_get_contents("$pkgDir/composer.json"), true);
$psr = (array) ($cj['autoload']['psr-4'] ?? []);
$psr = [$prefix . '\\' => 'src/'] + $psr;
foreach ($psr as $ns => $dir) {
    $d = $pkgDir . '/' . rtrim((string) $dir, '/');
    if ($ns === $prefix . '\\') {
        continue;
    }
    $left = is_dir($d) ? phpFiles($d) : [];
    if ($left === []) {
        unset($psr[$ns]);
    } else {
        foreach ($left as $l) { // файлы без класса (settings.php модуля и т. п.) — перенести вручную рядом с новым местом
            echo '  ВРУЧНУЮ: остался ' . substr($l, strlen($root) + 1) . " (старый префикс $ns в composer.json оставлен)\n";
        }
    }
}
$cj['autoload']['psr-4'] = $psr;
file_put_contents("$pkgDir/composer.json", json_encode($cj, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo "готово. Дальше: php tools/class-check.php, сборка, стенд.\n";
