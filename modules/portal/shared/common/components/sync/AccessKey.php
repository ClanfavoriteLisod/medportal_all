<?php

declare(strict_types=1);

namespace common\components\sync;

/**
 * Ключ входа пациента по ссылке (клиника и портал). Ссылка: <адрес портала>/patient/auth/link#k=<ключ>.
 *  — ключ: 32 знака base64url из 24 случайных байт (192 бита, random_bytes), не связан с ИД и телефоном пациента;
 *  — ключ стоит после «#»: браузер не отправляет эту часть адреса, поэтому она не попадает в журналы веб-сервера и прокси;
 *  — портал хранит только SHA-256 ключа; клиника хранит сам ключ зашифрованным (SecretBox), чтобы администратор видел ссылку всегда и мог войти в кабинет пациента.
 */
final class AccessKey
{
    public const BYTES = 24;
    public const PATH = '/patient/auth/link';

    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '=');
    }

    public static function valid($key): bool
    {
        return is_string($key) && preg_match('/^[A-Za-z0-9_-]{32,128}$/', $key) === 1;
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /** Ссылка для пациента: ключ — во фрагменте адреса. */
    public static function url(string $portalBase, string $key): string
    {
        return rtrim($portalBase, '/') . self::PATH . '#k=' . $key;
    }
}
