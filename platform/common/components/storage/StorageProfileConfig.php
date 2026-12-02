<?php

declare(strict_types=1);

namespace common\components\storage;

/**
 * Строка хранилища (+ ключ доступа) → конфигурация компонента (S3Storage, LocalStorage, RemoteStorage) и проверка введённых значений.
 * Без базы и без Yii: проверяется тестами.
 */
final class StorageProfileConfig
{
    public const DRIVERS = ['s3' => 'Amazon S3 (или совместимое)', 'r2' => 'Cloudflare R2', 'local' => 'Локальный диск сервера (только для разработки)'];
    /** Файлы на другом сервере, только подписанные ссылки (RemoteStorage). Создаёт не администратор: хранилище «local» с публичным адресом передаётся другой стороне как «remote». */
    public const REMOTE_DRIVER = 'remote';
    /** Прежнее имя драйвера «remote» (до 2026-12-02): принимается от клиники и из БД, пока не обновлены обе стороны. */
    public const REMOTE_DRIVER_OLD = 'clinic';
    public const ENCRYPTION = ['AES256' => 'SSE-S3 (AES256)', 'aws:kms' => 'SSE-KMS', 'none' => 'не требовать (бакет шифрует сам)'];

    /** Имя драйвера с учётом прежнего («clinic» → «remote»). */
    public static function driver(?string $driver): string
    {
        $d = (string) $driver;

        return $d === self::REMOTE_DRIVER_OLD ? self::REMOTE_DRIVER : $d;
    }

    /** Код хранилища: попадает в записи и в команды другой стороне. */
    public static function validCode(string $code): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_\-]{1,31}$/', $code) === 1 && !in_array($code, ['default', 'legacy'], true);
    }

    /**
     * @param array<string,mixed> $row строка storage_profile + access_key доступа
     * @param string|null $secret расшифрованный секрет доступа (у local/remote — ключ подписи ссылок)
     * @return array<string,mixed> конфигурация для Yii::createObject
     * @throws \InvalidArgumentException
     */
    public static function component(array $row, ?string $secret, ?string $code = null): array
    {
        $driver = self::driver((string) ($row['driver'] ?? 's3'));
        if ($driver === 'local') {
            $root = trim((string) ($row['local_root'] ?? ''));
            if ($root === '') {
                throw new \InvalidArgumentException('Не задан каталог локального хранилища.');
            }

            return ['class' => LocalStorage::class, 'root' => $root, 'signKey' => $secret, 'downloadParams' => $code !== null ? ['profile' => $code] : []];
        }
        if ($driver === self::REMOTE_DRIVER) {
            return ['class' => RemoteStorage::class, 'baseUrl' => trim((string) ($row['endpoint'] ?? '')), 'signKey' => $secret, 'profile' => (string) $code];
        }
        if ($driver === 'r2') {
            $bucket = trim((string) ($row['bucket'] ?? ''));
            if ($bucket === '') {
                throw new \InvalidArgumentException('Не задан бакет.');
            }
            $endpoint = self::r2Endpoint((string) ($row['endpoint'] ?? ''));
            if ($endpoint === '') {
                throw new \InvalidArgumentException('Не задан Account ID или адрес R2.');
            }

            return [
                'class' => S3Storage::class, 'bucket' => $bucket, 'region' => 'auto', 'endpoint' => $endpoint, 'usePathStyle' => true,
                'key' => trim((string) ($row['access_key'] ?? '')) !== '' ? trim((string) $row['access_key']) : null,
                'secret' => $secret !== null && $secret !== '' ? $secret : null,
                'encryption' => null, 'prefix' => self::prefix((string) ($row['prefix'] ?? '')), 'postPolicy' => false, 'checksumWhenRequired' => true,
            ];
        }
        if ($driver !== 's3') {
            throw new \InvalidArgumentException('Неизвестный драйвер хранилища: ' . $driver);
        }
        $bucket = trim((string) ($row['bucket'] ?? ''));
        if ($bucket === '') {
            throw new \InvalidArgumentException('Не задан бакет.');
        }
        $enc = (string) ($row['encryption'] ?? 'AES256');
        $cfg = [
            'class' => S3Storage::class,
            'bucket' => $bucket,
            'region' => trim((string) ($row['region'] ?? '')) !== '' ? trim((string) $row['region']) : 'eu-central-1',
            'key' => trim((string) ($row['access_key'] ?? '')) !== '' ? trim((string) $row['access_key']) : null,
            'secret' => $secret !== null && $secret !== '' ? $secret : null,
            'encryption' => $enc === 'none' ? null : $enc,
            'kmsKeyId' => $enc === 'aws:kms' && trim((string) ($row['kms_key_id'] ?? '')) !== '' ? trim((string) $row['kms_key_id']) : null,
            'prefix' => self::prefix((string) ($row['prefix'] ?? '')),
        ];
        if (trim((string) ($row['endpoint'] ?? '')) !== '') {
            $cfg['endpoint'] = trim((string) $row['endpoint']);
            $cfg['usePathStyle'] = (bool) ($row['path_style'] ?? false);
        }

        return $cfg;
    }

    /** Адрес R2: полный URL как есть или 32-символьный Account ID Cloudflare → https://<id>.r2.cloudflarestorage.com. Иначе пусто. */
    public static function r2Endpoint(string $v): string
    {
        $v = rtrim(trim($v), '/');
        if (preg_match('/^[0-9a-f]{32}$/i', $v) === 1) {
            return 'https://' . strtolower($v) . '.r2.cloudflarestorage.com';
        }

        return preg_match('#^https://[^\s/]+$#i', $v) === 1 ? $v : '';
    }

    /** Префикс ключей: без ведущего слэша, с конечным слэшем; пусто — без префикса. */
    public static function prefix(string $p): string
    {
        $p = trim(str_replace('\\', '/', $p), " /\t");

        return $p === '' ? '' : $p . '/';
    }

    /** Проверка полей хранилища (без ключей): список ошибок для администратора. @return string[] */
    public static function validate(array $row): array
    {
        $e = [];
        if (!self::validCode((string) ($row['code'] ?? ''))) {
            $e[] = 'Код: 2–32 символа, латиница в нижнем регистре, цифры, «-» и «_»; «default» и «legacy» зарезервированы.';
        }
        if (trim((string) ($row['name'] ?? '')) === '') {
            $e[] = 'Укажите название.';
        }
        $driver = self::driver((string) ($row['driver'] ?? ''));
        if ($driver === self::REMOTE_DRIVER) {
            if (preg_match('#^https?://[^\s/]+#i', trim((string) ($row['endpoint'] ?? ''))) !== 1) {
                $e[] = 'Адрес сервера с файлами для скачивания: https://хост[:порт].';
            }
        } elseif (!isset(self::DRIVERS[$driver])) {
            $e[] = 'Выберите драйвер.';
        } elseif ($driver === 'r2') {
            if (preg_match('/^[a-z0-9][a-z0-9\-]{1,61}[a-z0-9]$/', trim((string) ($row['bucket'] ?? ''))) !== 1) {
                $e[] = 'Бакет R2: 3–63 символа, строчные латинские буквы, цифры и «-».';
            }
            if (self::r2Endpoint((string) ($row['endpoint'] ?? '')) === '') {
                $e[] = 'Account ID Cloudflare (32 символа) или адрес https://<id>.r2.cloudflarestorage.com.';
            }
        } elseif ($driver === 's3') {
            if (preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', trim((string) ($row['bucket'] ?? ''))) !== 1) {
                $e[] = 'Бакет: 3–63 символа, строчные латинские буквы, цифры, «.» и «-».';
            }
            $ep = trim((string) ($row['endpoint'] ?? ''));
            if ($ep !== '' && preg_match('#^https?://[^\s/]+#i', $ep) !== 1) {
                $e[] = 'Адрес endpoint: https://хост[:порт].';
            }
            if (!isset(self::ENCRYPTION[(string) ($row['encryption'] ?? '')])) {
                $e[] = 'Выберите вариант шифрования.';
            }
        } else {
            $root = trim((string) ($row['local_root'] ?? ''));
            if ($root === '' || str_contains($root, '..') || ($root[0] !== '/' && $root[0] !== '@')) {
                $e[] = 'Каталог: абсолютный путь (/var/…) или алиас (@core-runtime/…), без «..».';
            }
            $ep = trim((string) ($row['endpoint'] ?? ''));
            if ($ep !== '' && preg_match('#^https?://[^\s/]+#i', $ep) !== 1) {
                $e[] = 'Адрес сервера с файлами для скачивания: https://хост[:порт].';
            }
        }

        return $e;
    }

    /**
     * Проверка доступа для драйвера хранилища. @return string[]
     *
     * @param bool $secretGiven секрет задан (новый или сохранённый)
     */
    public static function validateAccess(string $driver, ?string $accessKey, bool $secretGiven): array
    {
        $driver = self::driver($driver);
        $key = trim((string) $accessKey);
        if ($driver === 'r2' && ($key === '' || !$secretGiven)) {
            return ['Для R2 нужны Access Key ID и Secret Access Key (R2 → Manage API tokens).'];
        }
        if ($driver === 's3' && $key !== '' && !$secretGiven) {
            return ['Для ключа доступа нужен и секретный ключ.'];
        }
        if ($driver === 's3' && $key === '' && $secretGiven) {
            return ['Для секретного ключа нужен и ключ доступа (Access Key ID).'];
        }
        if ($driver === self::REMOTE_DRIVER && !$secretGiven) {
            return ['Нужен ключ подписи ссылок.'];
        }

        return [];
    }
}
