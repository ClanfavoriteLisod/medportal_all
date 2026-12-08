<?php

declare(strict_types=1);

namespace common\components\misdoc;

use Yii;
use yii\caching\ArrayCache;
use yii\caching\CacheInterface;

/**
 * Кеш данных МИС (настройки шаблонов, колонтитулы, справочники) — в кеше приложения, не в БД. Время — настройка misdoc.cache_minutes
 * (0 — без кеша: каждый раз из МИС).
 */
final class MisDocCache
{
    private static ?CacheInterface $fallback = null;

    public static function get(string $key, callable $load)
    {
        $ttl = max(0, (int) (Yii::$app->settings->get('misdoc.cache_minutes') ?? 10)) * 60;
        if ($ttl === 0) {
            return $load();
        }
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : (self::$fallback ??= new ArrayCache());
        $k = 'misdoc:' . $key;
        $v = $cache->get($k);
        if ($v !== false) {
            return $v;
        }
        $v = $load();
        $cache->set($k, $v, $ttl);

        return $v;
    }

    /** Положить значение (собрано заново). */
    public static function set(string $key, $value): void
    {
        $ttl = max(0, (int) (Yii::$app->settings->get('misdoc.cache_minutes') ?? 10)) * 60;
        if ($ttl > 0) {
            (Yii::$app->has('cache') ? Yii::$app->cache : (self::$fallback ??= new ArrayCache()))->set('misdoc:' . $key, $value, $ttl);
        }
    }

    /** Сброс (кнопка «Обновить из МИС» на странице шаблонов): ключи с номером поколения. */
    public static function flush(int $branchId): void
    {
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : (self::$fallback ??= new ArrayCache());
        $cache->set('misdoc:gen:' . $branchId, time(), 0);
    }

    public static function gen(int $branchId): string
    {
        $cache = Yii::$app->has('cache') ? Yii::$app->cache : (self::$fallback ??= new ArrayCache());

        return (string) ($cache->get('misdoc:gen:' . $branchId) ?: '0');
    }
}
