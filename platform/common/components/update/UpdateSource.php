<?php

declare(strict_types=1);

namespace common\components\update;

use common\components\security\SystemSecret;
use Yii;

/**
 * Версии из релизов поставщика (spec/BACKUP-UPDATE.md, 3.1): GitHub или Gitea, API у них по смыслу одинаковый
 * (/repos/{владелец}/{репо}/releases, вложения, build.json). Источник (адрес API, репозиторий, имя набора) — в коде (params update.*),
 * ключ только на чтение — секрет update.token. Здесь — для показа в backend и проверки; ставит набор служба от root (scripts/ops-fetch.php).
 */
final class UpdateSource
{
    public static function api(): string
    {
        return rtrim((string) (Yii::$app->params['update.api'] ?? 'https://api.github.com'), '/');
    }

    public static function repo(): string
    {
        return (string) (Yii::$app->params['update.repo'] ?? '');
    }

    public static function set(): string
    {
        return (string) (Yii::$app->params['update.set'] ?? '');
    }

    public static function configured(): bool
    {
        return preg_match('#^[\w.-]+/[\w.-]+$#', self::repo()) === 1 && self::set() !== '';
    }

    /** Разрешена ли версия (ref — тег или ветка) настройкой update.allowed. */
    public static function allowed(string $ref): bool
    {
        foreach (preg_split('/[\s,]+/', (string) (Yii::$app->settings->get('update.allowed') ?? 'v*, main'), -1, PREG_SPLIT_NO_EMPTY) as $pat) {
            if (fnmatch($pat, $ref)) {
                return true;
            }
        }

        return false;
    }

    /** Ветка или тег релиза: предрелиз branch-<ветка> → ветка (дефисы в имени ветки не восстанавливаются — берём из build.json). */
    public static function refOf(array $release, ?array $build = null): string
    {
        if ($build !== null && !empty($build['ref'])) {
            return (string) $build['ref'];
        }
        $tag = (string) ($release['tag_name'] ?? '');

        return str_starts_with($tag, 'branch-') ? substr($tag, 7) : $tag;
    }

    /** @return array<int,array<string,mixed>> релизы, новые сверху */
    public static function releases(int $limit = 30): array
    {
        $r = self::get('/repos/' . self::repo() . '/releases?per_page=' . $limit);

        return is_array($r) ? $r : [];
    }

    /** @return array<string,mixed>|null */
    public static function release(string $tag): ?array
    {
        try {
            $r = self::get('/repos/' . self::repo() . '/releases/tags/' . rawurlencode($tag));
        } catch (\RuntimeException $e) {
            return null;
        }

        return is_array($r) ? $r : null;
    }

    /** build.json релиза (вложение). @return array<string,mixed>|null */
    public static function buildJson(array $release): ?array
    {
        foreach ((array) ($release['assets'] ?? []) as $a) {
            if (($a['name'] ?? '') === 'build.json') {
                $j = json_decode(self::download((string) $a['url']), true);

                return is_array($j) ? $j : null;
            }
        }

        return null;
    }

    /** GET JSON API поставщика. */
    public static function get(string $path)
    {
        $body = self::http(self::api() . $path, 'application/json');
        $j = json_decode($body, true);
        if ($j === null && trim($body) !== 'null') {
            throw new \RuntimeException('Поставщик версий ответил не JSON.');
        }

        return $j;
    }

    public static function download(string $url): string
    {
        return self::http($url, 'application/octet-stream');
    }

    /** GET с ключом; переадресацию (GitHub отдаёт вложения со своего хранилища) — без ключа. */
    private static function http(string $url, string $accept, int $hops = 0): string
    {
        $h = ['Accept: ' . $accept, 'User-Agent: core-update'];
        $token = SystemSecret::get('update.token');
        if ($hops === 0 && $token !== null && $token !== '') {
            $h[] = 'Authorization: token ' . $token;
        }
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'header' => implode("\r\n", $h), 'timeout' => 60, 'ignore_errors' => true, 'follow_location' => 0]]);
        $body = @file_get_contents($url, false, $ctx);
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
            return self::http($loc, $accept, $hops + 1);
        }
        if ($body === false || $code >= 400 || $code === 0) {
            throw new \RuntimeException('Поставщик версий: ' . ($code ? 'HTTP ' . $code : 'нет связи') . ($code === 401 || $code === 404 ? ' (проверьте ключ update.token и доступ к репозиторию ' . self::repo() . ')' : ''));
        }

        return (string) $body;
    }
}
