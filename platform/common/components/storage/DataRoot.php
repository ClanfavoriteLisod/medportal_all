<?php
// namespace common\components\storage

declare(strict_types=1);

namespace common\components\storage;

use Yii;

/**
 * Каталог тяжёлых данных проекта: <проект>/runtime/storage_disk (алиас @core-runtime — common/config/bootstrap.php).
 *
 * Сюда пишет всё тяжёлое: хранилище (LocalStorage), файлы приложения, временные файлы обработки (WorkDir).
 * На сервере сюда можно смонтировать отдельный диск (скрипт приложения, например setup-data-disk.sh).
 * Остальное (кэш, сессии, журналы, отладка) пишется в runtime как обычно и от диска не зависит.
 *
 * Диск «обязателен», если рядом с проектом есть файл .data-disk-required (его создаёт setup-data-disk.sh). Тогда без диска
 * (на нём лежит отметка .data-disk) работа с файлами ждёт (воркеры не берут задания, загрузки отклоняются), а остальное
 * продолжает работать. Без файла .data-disk-required (разработка, хостинг) каталог — обычная папка проекта.
 */
final class DataRoot
{
    public const DIR = 'storage_disk';
    public const MARKER = '.data-disk';
    public const REQUIRED = '.data-disk-required';

    private static function runtime(): string
    {
        return rtrim((string) Yii::getAlias('@core-runtime'), '/');
    }

    /** Каталог данных (точка монтирования диска). */
    public static function path(): string
    {
        return self::runtime() . '/' . self::DIR;
    }

    /** Подкаталог данных (например storage/data, tmp; свои — у приложения). */
    public static function sub(string $name): string
    {
        return self::path() . '/' . ltrim($name, '/');
    }

    /** Нужен ли диск (создан setup-data-disk.sh). */
    public static function required(): bool
    {
        return is_file(dirname(self::runtime()) . '/' . self::REQUIRED);
    }

    /** Диск подключён: на нём есть отметка. */
    public static function mounted(): bool
    {
        return is_file(self::path() . '/' . self::MARKER);
    }

    /** Можно работать с файлами: диск не обязателен либо подключён и доступен для записи. */
    public static function ready(): bool
    {
        if (!self::required()) {
            $dir = self::path();

            return is_dir($dir) || @mkdir($dir, 0775, true) || is_dir($dir);
        }

        return self::mounted() && is_writable(self::path());
    }

    /** @throws DataDiskUnavailable */
    public static function assertReady(): void
    {
        if (!self::ready()) {
            throw new DataDiskUnavailable('Диск данных недоступен (' . self::path() . '): работа с файлами приостановлена до его подключения.');
        }
    }

    /** Путь лежит внутри каталога данных. */
    public static function contains(string $path): bool
    {
        $base = self::path();

        return $path === $base || strpos($path, $base . '/') === 0;
    }
}
