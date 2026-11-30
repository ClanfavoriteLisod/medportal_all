<?php

declare(strict_types=1);

namespace common\components\sync;

/**
 * Подпись запросов клиника → портал (ТЗ Син-2, Син-4): HMAC-SHA256 над методом, путём, меткой времени, случайным номером (nonce) и телом.
 * Один и тот же код у клиники (подписывает) и у портала (проверяет), поэтому они не могут разойтись.
 *
 * Заголовки: X-Clinic-Key-Id (номер ключа — допускает смену секрета без остановки), X-Clinic-Timestamp (unix), X-Clinic-Nonce (16–64 hex),
 * X-Clinic-Signature = hex(HMAC-SHA256(secret, METHOD "\n" PATH "\n" TIMESTAMP "\n" NONCE "\n" sha256hex(BODY))).
 * Портал отклоняет запрос с меткой времени вне окна (по умолчанию ±5 минут) и повторившимся nonce (см. ApiNonce) — повторить перехваченный запрос нельзя.
 * Секрет по сети не передаётся; обмен — только по HTTPS (тело содержит данные пациентов).
 */
final class ClinicSignature
{
    public const WINDOW_SEC = 300;
    public const HEADER_KEY = 'X-Clinic-Key-Id';
    public const HEADER_TIME = 'X-Clinic-Timestamp';
    public const HEADER_NONCE = 'X-Clinic-Nonce';
    public const HEADER_SIGNATURE = 'X-Clinic-Signature';

    public const ERR_KEY = 'unknown_key';
    public const ERR_TIME = 'bad_timestamp';
    public const ERR_NONCE = 'bad_nonce';
    public const ERR_SIGNATURE = 'bad_signature';

    public static function canonical(string $method, string $path, int $timestamp, string $nonce, string $body): string
    {
        return strtoupper($method) . "\n" . $path . "\n" . $timestamp . "\n" . $nonce . "\n" . hash('sha256', $body);
    }

    public static function sign(string $secret, string $method, string $path, int $timestamp, string $nonce, string $body): string
    {
        return hash_hmac('sha256', self::canonical($method, $path, $timestamp, $nonce, $body), $secret);
    }

    public static function newNonce(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * Заголовки подписанного запроса.
     *
     * @return array<string,string>
     */
    public static function headers(string $keyId, string $secret, string $method, string $path, string $body, ?int $timestamp = null, ?string $nonce = null): array
    {
        $timestamp = $timestamp ?? time();
        $nonce = $nonce ?? self::newNonce();

        return [
            self::HEADER_KEY => $keyId,
            self::HEADER_TIME => (string) $timestamp,
            self::HEADER_NONCE => $nonce,
            self::HEADER_SIGNATURE => self::sign($secret, $method, $path, $timestamp, $nonce, $body),
        ];
    }

    /**
     * Проверка на стороне портала. Не проверяет повтор nonce (это делает хранилище nonce в базе), только форму.
     *
     * @param array<string,string> $secrets номер ключа => секрет (несколько ключей — при смене секрета)
     * @return string|null null — подпись верна; иначе ERR_*
     */
    public static function verify(array $secrets, string $keyId, string $method, string $path, string $body, string $timestamp, string $nonce, string $signature, int $now, int $window = self::WINDOW_SEC): ?string
    {
        if (!isset($secrets[$keyId]) || $secrets[$keyId] === '') {
            return self::ERR_KEY;
        }
        if (preg_match('/^\d{9,12}$/', $timestamp) !== 1 || abs($now - (int) $timestamp) > $window) {
            return self::ERR_TIME;
        }
        if (preg_match('/^[0-9a-f]{16,64}$/', $nonce) !== 1) {
            return self::ERR_NONCE;
        }
        $expected = self::sign((string) $secrets[$keyId], $method, $path, (int) $timestamp, $nonce, $body);
        if (preg_match('/^[0-9a-f]{64}$/', $signature) !== 1 || !hash_equals($expected, $signature)) {
            return self::ERR_SIGNATURE;
        }

        return null;
    }
}
