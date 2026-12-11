<?php
/**
 * ops-fetch.php — скачать и распаковать набор версии для установки (вызывает ops-runner.sh от root; без Yii и без базы).
 * Источник берётся из кода проекта (common/config/params.php + app-params.php: update.api, update.repo, update.set — файлы root),
 * из заявки — только тег релиза. sha256 набора сверяется с файлом .sha256 и с build.json релиза.
 *   php ops-fetch.php <корень проекта> <тег> <файл с ключом или -> <каталог назначения>
 * Код выхода 0 и последняя строка «OK <путь к распакованному набору> <коммит>».
 */
declare(strict_types=1);

[$root, $tag, $tokenFile, $dest] = array_slice($argv, 1) + [null, null, null, null];
if (!$root || !$tag || !$dest || preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $tag) !== 1 || str_contains($tag, '..')) {
    fwrite(STDERR, "использование: ops-fetch.php <корень> <тег> <ключ|-> <каталог>\n");
    exit(2);
}
$base = require $root . '/common/config/params.php'; // сам подмешивает app-params.php
$api = rtrim((string) ($base['update.api'] ?? ''), '/');
$repo = (string) ($base['update.repo'] ?? '');
$set = (string) ($base['update.set'] ?? '');
if ($api === '' || preg_match('#^[\w.-]+/[\w.-]+$#', $repo) !== 1 || preg_match('#^[\w.-]+$#', $set) !== 1) {
    fwrite(STDERR, "источник версий не задан в коде (update.api, update.repo, update.set)\n");
    exit(3);
}
$token = $tokenFile !== '-' && is_file($tokenFile) ? trim((string) file_get_contents($tokenFile)) : '';

function get(string $url, string $accept, string $token, ?string $saveTo = null, int $hops = 0): string
{
    $h = ['Accept: ' . $accept, 'User-Agent: core-update'];
    if ($hops === 0 && $token !== '') {
        $h[] = 'Authorization: token ' . $token;
    }
    $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $h), 'timeout' => 600, 'ignore_errors' => true, 'follow_location' => 0]]);
    $in = @fopen($url, 'r', false, $ctx);
    $code = 0;
    $loc = null;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
            $code = (int) $m[1];
        } elseif (stripos($line, 'Location:') === 0) {
            $loc = trim(substr($line, 9));
        }
    }
    if ($code >= 300 && $code < 400 && $loc !== null && $hops < 5) {
        if ($in) {
            fclose($in);
        }

        return get($loc, $accept, $token, $saveTo, $hops + 1);
    }
    if (!$in || $code >= 400 || $code === 0) {
        throw new RuntimeException('HTTP ' . $code . ' ' . preg_replace('#\?.*$#', '', $url));
    }
    if ($saveTo !== null) {
        $out = fopen($saveTo, 'w');
        stream_copy_to_stream($in, $out);
        fclose($out);
        fclose($in);

        return $saveTo;
    }
    $s = stream_get_contents($in);
    fclose($in);

    return (string) $s;
}

try {
    $rel = json_decode(get("$api/repos/$repo/releases/tags/" . rawurlencode($tag), 'application/json', $token), true);
    $assets = [];
    foreach ((array) ($rel['assets'] ?? []) as $a) {
        $assets[(string) $a['name']] = (string) $a['url'];
    }
    foreach (["$set.zip", "$set.zip.sha256", 'build.json'] as $need) {
        if (!isset($assets[$need])) {
            throw new RuntimeException("в релизе $tag нет $need");
        }
    }
    $build = json_decode(get($assets['build.json'], 'application/octet-stream', $token), true);
    $shaFile = strtolower(trim(explode(' ', trim(get($assets["$set.zip.sha256"], 'application/octet-stream', $token)))[0]));
    $shaBuild = strtolower((string) ($build['sets'][$set]['sha256'] ?? ''));
    if (!is_dir($dest)) {
        mkdir($dest, 0700, true);
    }
    $commit = preg_replace('/[^0-9a-f]/', '', (string) ($build['commit'] ?? '')) ?: 'unknown';
    $dir = $dest . '/' . substr($commit, 0, 12);
    $zip = $dir . '.zip';
    get($assets["$set.zip"], 'application/octet-stream', $token, $zip);
    $sha = hash_file('sha256', $zip);
    if ($sha !== $shaFile || $sha !== $shaBuild) {
        @unlink($zip);
        throw new RuntimeException("sha256 набора не сходится ($sha / .sha256 $shaFile / build.json $shaBuild)");
    }
    exec('rm -rf ' . escapeshellarg($dir) . ' && mkdir -p ' . escapeshellarg($dir) . ' && unzip -q ' . escapeshellarg($zip) . ' -d ' . escapeshellarg($dir) . ' 2>&1', $o, $rc);
    if ($rc !== 0) {
        throw new RuntimeException('unzip: ' . implode(' ', $o) . ' (apt install unzip)');
    }
    file_put_contents($dir . '/build.json', json_encode($build, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    echo "релиз $tag: коммит $commit, sha256 сходится\n";
    echo "OK $dir/$set $commit\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
