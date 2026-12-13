<?php

/**
 * Помощник для release.sh, hotfix.sh и deploy.sh: пакеты medportal корня (composer.json / composer.lock) и их git-клоны в vendor/medportal.
 *
 *   php tools/pkg.php list [lock-файл]               имя, каталог, коммит и версия из composer.lock (по строке на пакет, через табуляцию)
 *   php tools/pkg.php constraint <composer.json> <c>  у всех medportal/* в require поставить ограничение <c> (^1.0 в main, dev-main в dev)
 *   php tools/pkg.php next <тег|-> [patch|minor|major] следующая версия (нет тегов → v1.0.0)
 *   php tools/pkg.php check <prod|release|dev>       состояние клонов против composer.lock: prod и release — ошибки (код 1), dev — предупреждения;
 *                                                     prod ещё требует ветку main и версии с тегом
 *
 * Правило: на prod — только версии пакетов с тегом из composer.lock, клон пакета ровно на этом коммите, без правок, коммит запушен.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$cmd = $argv[1] ?? '';

/** @return list<array{name:string,short:string,dir:string,ref:string,version:string}> */
function packages(string $root, ?string $lockFile = null): array
{
    $json = json_decode((string) @file_get_contents("$root/composer.json"), true) ?: [];
    $lock = json_decode((string) @file_get_contents($lockFile ?? "$root/composer.lock"), true) ?: [];
    $locked = [];
    foreach ($lock['packages'] ?? [] as $p) {
        $locked[$p['name']] = ['ref' => (string) ($p['source']['reference'] ?? ''), 'version' => (string) ($p['version'] ?? '')];
    }
    $out = [];
    foreach (array_keys($json['require'] ?? []) as $name) {
        if (!str_starts_with($name, 'medportal/')) {
            continue;
        }
        $short = substr($name, strlen('medportal/'));
        $out[] = ['name' => $name, 'short' => $short, 'dir' => "$root/vendor/medportal/$short",
            'ref' => $locked[$name]['ref'] ?? '', 'version' => $locked[$name]['version'] ?? ''];
    }

    return $out;
}

function git(string $dir, string $args): string
{
    $out = [];
    $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'; // PHP на Windows запускает команды через cmd: там нет /dev/null
    exec('git -C ' . escapeshellarg($dir) . ' ' . $args . ' 2>' . $null, $out, $rc);

    return $rc === 0 ? trim(implode("\n", $out)) : '';
}

switch ($cmd) {
    case 'list':
        foreach (packages($root, $argv[2] ?? null) as $p) {
            echo implode("\t", [$p['name'], $p['short'], $p['dir'], $p['ref'] ?: '-', $p['version'] ?: '-']), "\n";
        }
        exit(0);

    case 'constraint':
        $file = $argv[2] ?? '';
        $c = $argv[3] ?? '';
        $s = (string) @file_get_contents($file);
        if ($s === '' || $c === '') {
            fwrite(STDERR, "нужно: constraint <composer.json> <ограничение>\n");
            exit(2);
        }
        // только строки require вида "medportal/<имя>": "…" — форматирование файла не меняется
        $s = preg_replace('~("medportal/[a-z0-9-]+"\s*:\s*)"[^"]*"~', '$1"' . addcslashes($c, '\\$') . '"', $s);
        file_put_contents($file, $s);
        exit(0);

    case 'next':
        $tag = $argv[2] ?? '-';
        $kind = $argv[3] ?? 'patch';
        if ($tag === '-' || !preg_match('/^v(\d+)\.(\d+)\.(\d+)$/', $tag, $m)) {
            echo "v1.0.0\n";
            exit(0);
        }
        [$a, $b, $c] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        echo match ($kind) {
            'major' => 'v' . ($a + 1) . '.0.0',
            'minor' => "v$a." . ($b + 1) . '.0',
            default => "v$a.$b." . ($c + 1),
        }, "\n";
        exit(0);

    case 'check':
        $mode = $argv[2] ?? 'dev';
        $prod = $mode === 'prod';
        $strict = $prod || $mode === 'release';
        $problems = [];
        if (!is_file("$root/composer.lock")) {
            $problems[] = 'нет composer.lock в корне: composer install и закоммитить composer.lock';
        } elseif (git($root, 'ls-files composer.lock') === '') {
            $problems[] = 'composer.lock не в git: закоммитить его (иначе CI и другие места соберут другие версии пакетов)';
        }
        foreach (is_file("$root/composer.lock") ? packages($root) : [] as $p) {
            $n = $p['name'];
            if (!is_dir($p['dir'] . '/.git')) {
                $problems[] = "$n: нет git-клона в vendor/medportal/{$p['short']} (composer install --prefer-source)";
                continue;
            }
            $head = git($p['dir'], 'rev-parse HEAD');
            if ($strict && git($p['dir'], 'status --porcelain --untracked-files=no') !== '') {
                $problems[] = "$n: незакоммиченные правки";
            }
            if ($p['ref'] === '') {
                $problems[] = "$n: нет в composer.lock (composer update $n)";
            } elseif ($head !== $p['ref']) {
                $problems[] = "$n: клон на " . substr($head, 0, 7) . ', а в composer.lock ' . substr($p['ref'], 0, 7)
                    . ($prod ? ' (git checkout ' . ($p['version'] !== '' ? $p['version'] : substr($p['ref'], 0, 7)) . ' в пакете или composer install)' : " (composer update $n и закоммитить composer.lock)");
            }
            if ($prod && $p['version'] !== '' && !preg_match('/^v?\d+\.\d+\.\d+$/', $p['version'])) {
                $problems[] = "$n: в composer.lock не версия, а {$p['version']} — на prod только версии с тегом (tools/release.sh)";
            }
            if ($strict && $p['ref'] !== '' && git($p['dir'], 'branch -r --contains ' . escapeshellarg($p['ref'])) === '' && git($p['dir'], 'tag --contains ' . escapeshellarg($p['ref'])) === '') {
                $problems[] = "$n: коммит " . substr($p['ref'], 0, 7) . ' из composer.lock не запушен (сначала push пакета, потом medportal_all)';
            }
        }
        if ($prod) {
            $branch = git($root, 'rev-parse --abbrev-ref HEAD');
            if ($branch !== 'main') {
                $problems[] = "medportal_all: ветка $branch — prod выкладывается только из main (tools/release.sh)";
            }
            if (git($root, 'status --porcelain --untracked-files=no') !== '') {
                $problems[] = 'medportal_all: незакоммиченные правки';
            }
            if (git($root, 'rev-list --count @{u}..HEAD') !== '0') {
                $problems[] = 'medportal_all: коммиты main не запушены (или нет origin/main)';
            }
        }
        foreach ($problems as $line) {
            fwrite(STDERR, ($strict ? 'ОШИБКА: ' : 'внимание: ') . $line . "\n");
        }
        exit($strict && $problems !== [] ? 1 : 0);

    default:
        fwrite(STDERR, "команды: list, constraint, next, check (подробно — в начале tools/pkg.php)\n");
        exit(2);
}
