<?php

declare(strict_types=1);

namespace common\components\storage;

use Yii;

/**
 * Проверка, что объект действительно есть в текущем хранилище (а не только записан в базе): ключ мог остаться от прежнего хранилища (смена S3 на локальное и
 * обратно), объект могли удалить по правилу жизненного цикла бакета. Только читает (exists). Ошибка связи — «не удалось проверить», а не «нет».
 * Каждая проверка — платная операция чтения хранилища (HEAD; у Cloudflare R2 — «Class B»), поэтому подтверждённое «файл на месте» запоминается
 * в кэше приложения на storage.check_cache_minutes минут (0 — не запоминать); «нет» и ошибки не запоминаются, удалённое системой забывается сразу.
 */
final class StorageCheck
{
    public const OK = 'ok';
    public const MISSING = 'missing';
    public const UNKNOWN = 'unknown';

    /** @var array<string,array{0:string,1:?string}> кэш на запрос */
    private static $cache = [];

    /**
     * @param bool $fresh спросить хранилище, не глядя в кэш (перед действием, которому важен точный ответ)
     * @return array{0:string,1:?string} [OK|MISSING|UNKNOWN, текст ошибки]
     */
    public static function check(?string $key, ?string $code = null, bool $fresh = false): array
    {
        if ($key === null || $key === '') {
            return [self::MISSING, null];
        }
        $ck = (string) $code . '|' . $key;
        if (!$fresh && isset(self::$cache[$ck])) {
            return self::$cache[$ck];
        }
        $ttl = self::ttl();
        $cache = $ttl > 0 && Yii::$app->has('cache') ? Yii::$app->cache : null;
        if (!$fresh && $cache !== null && $cache->get(self::cacheKey($ck)) === self::OK) {
            return self::$cache[$ck] = [self::OK, null];
        }
        try {
            $r = self::$cache[$ck] = [StorageRegistry::forCode($code)->exists($key) ? self::OK : self::MISSING, null];
        } catch (\Throwable $e) {
            return self::$cache[$ck] = [self::UNKNOWN, mb_strimwidth($e->getMessage(), 0, 160, '…')];
        }
        if ($cache !== null) {
            $r[0] === self::OK ? $cache->set(self::cacheKey($ck), self::OK, $ttl) : $cache->delete(self::cacheKey($ck));
        }

        return $r;
    }

    /** Забыть запомненное «файл на месте» (объект удалён или заменён системой). */
    public static function forget(?string $key, ?string $code = null): void
    {
        if ($key === null || $key === '') {
            return;
        }
        $ck = (string) $code . '|' . $key;
        unset(self::$cache[$ck]);
        if (Yii::$app->has('cache')) {
            Yii::$app->cache->delete(self::cacheKey($ck));
        }
    }

    /** Время, на которое запоминается «файл на месте», секунд (настройка storage.check_cache_minutes; нет настройки — 10 минут). */
    private static function ttl(): int
    {
        $min = 10;
        try {
            if (Yii::$app->has('settings')) {
                $min = (int) (Yii::$app->settings->get('storage.check_cache_minutes') ?? 10);
            }
        } catch (\Throwable $e) {
            // настройки нет в схеме приложения — умолчание
        }

        return max(0, $min) * 60;
    }

    private static function cacheKey(string $ck): string
    {
        return 'storage-check:' . sha1($ck);
    }

    /** Удаляет объект в хранилище записи (по её коду), не падая при ошибке (старого хранилища может уже не быть). */
    public static function dropQuietly(?string $key, ?string $code = null): void
    {
        if ($key === null || $key === '') {
            return;
        }
        self::forget($key, $code);
        try {
            StorageRegistry::forCode($code)->delete($key);
        } catch (\Throwable $e) {
            Yii::warning('Не удалось удалить объект ' . $key . ': ' . $e->getMessage(), 'storage');
        }
    }
}
