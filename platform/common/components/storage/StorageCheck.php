<?php

declare(strict_types=1);

namespace common\components\storage;

use Yii;

/**
 * Проверка, что объект действительно есть в текущем хранилище (а не только записан в базе): ключ мог остаться от прежнего хранилища (смена S3 на локальное и
 * обратно), объект могли удалить по правилу жизненного цикла бакета. Только читает (exists). Ошибка связи — «не удалось проверить», а не «нет».
 */
final class StorageCheck
{
    public const OK = 'ok';
    public const MISSING = 'missing';
    public const UNKNOWN = 'unknown';

    /** @var array<string,array{0:string,1:?string}> кэш на запрос */
    private static $cache = [];

    /** @return array{0:string,1:?string} [OK|MISSING|UNKNOWN, текст ошибки] */
    public static function check(?string $key, ?string $code = null): array
    {
        if ($key === null || $key === '') {
            return [self::MISSING, null];
        }
        $ck = (string) $code . '|' . $key;
        if (isset(self::$cache[$ck])) {
            return self::$cache[$ck];
        }
        try {
            return self::$cache[$ck] = [StorageRegistry::forCode($code)->exists($key) ? self::OK : self::MISSING, null];
        } catch (\Throwable $e) {
            return self::$cache[$ck] = [self::UNKNOWN, mb_strimwidth($e->getMessage(), 0, 160, '…')];
        }
    }

    /** Удаляет объект в хранилище записи (по её коду), не падая при ошибке (старого хранилища может уже не быть). */
    public static function dropQuietly(?string $key, ?string $code = null): void
    {
        if ($key === null || $key === '') {
            return;
        }
        try {
            StorageRegistry::forCode($code)->delete($key);
        } catch (\Throwable $e) {
            Yii::warning('Не удалось удалить объект ' . $key . ': ' . $e->getMessage(), 'storage');
        }
    }
}
