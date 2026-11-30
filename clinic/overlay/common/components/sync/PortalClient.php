<?php

declare(strict_types=1);

namespace common\components\sync;

/**
 * Один подписанный POST клиника → портал (HMAC, ClinicSignature). Без зависимостей от Yii и базы — проверяется на любом сервере.
 * Исходящее соединение по HTTPS; http:// только при явном разрешении (разработка): тело содержит данные пациентов.
 */
final class PortalClient
{
    public const COMMANDS_PATH = '/clinicapi/commands';

    /** Ответ портала неуспешный и повторять бесполезно: команда некорректна (портал не принимает её такой). */
    public const PERMANENT_HTTP = [400, 404, 410, 413, 422];

    /**
     * @return array{ok:bool,http:int,body:string,permanent:bool,error:?string}
     */
    public static function post(string $baseUrl, string $path, string $keyId, string $secret, string $json, int $timeoutSec = 20, bool $allowInsecure = false, ?string $caCertPem = null, bool $verifyHost = true): array
    {
        $parts = parse_url(rtrim($baseUrl, '/'));
        if ($parts === false || !isset($parts['scheme'], $parts['host'])) {
            return self::fail(0, '', \common\components\i18n\Tr::src('Некорректный адрес портала.'));
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && !($allowInsecure && $scheme === 'http')) {
            return self::fail(0, '', 'Адрес портала должен начинаться с https:// (http:// — только при включённом разрешении для разработки).');
        }
        $prefix = rtrim((string) ($parts['path'] ?? ''), '/');
        $fullPath = $prefix . $path;                       // путь, который увидит портал, подписывается целиком
        $url = $scheme . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $fullPath;
        $headers = ClinicSignature::headers($keyId, $secret, 'POST', $fullPath, $json);
        $lines = ['Content-Type: application/json', 'Accept: application/json'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        // Самоподписанный сертификат портала: закреплённый PEM становится единственным доверенным (проверка подлинности сохраняется).
        // Имя узла можно не сверять только при закреплённом сертификате (адрес портала задан IP или иным именем, чем в сертификате).
        $caFile = null;
        if ($caCertPem !== null && trim($caCertPem) !== '') {
            $caFile = self::caFile($caCertPem);
            if ($caFile === null) {
                return self::fail(0, '', 'Не удалось подготовить закреплённый сертификат портала (временный каталог недоступен для записи).');
            }
        } else {
            $verifyHost = true;
        }

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => $lines,
                CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => min(10, $timeoutSec), CURLOPT_TIMEOUT => $timeoutSec,
                CURLOPT_FOLLOWLOCATION => false, // редирект с https на http подписанный запрос не повторяем
                CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => $verifyHost ? 2 : 0,
            ] + ($caFile !== null ? [CURLOPT_CAINFO => $caFile] : []));
            $body = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = $body === false ? curl_error($ch) : null;
            curl_close($ch);
            if ($body === false) {
                return self::fail(0, '', \common\components\i18n\Tr::fmt('Нет связи с порталом: {error}', ['error' => $err . self::explainTls((string) $err)]));
            }
        } else {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $lines), 'content' => $json, 'timeout' => $timeoutSec, 'ignore_errors' => true, 'follow_location' => 0],
                'ssl' => ['verify_peer' => true, 'verify_peer_name' => $verifyHost] + ($caFile !== null ? ['cafile' => $caFile] : [])]);
            $body = @file_get_contents($url, false, $ctx);
            if ($body === false) {
                return self::fail(0, '', \common\components\i18n\Tr::src('Нет связи с порталом (проверьте адрес, сеть и сертификат HTTPS).'));
            }
            $http = 0;
            foreach ($http_response_header ?? [] as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m) === 1) {
                    $http = (int) $m[1];
                }
            }
        }
        if ($http >= 200 && $http < 300) {
            return ['ok' => true, 'http' => $http, 'body' => (string) $body, 'permanent' => false, 'error' => null];
        }

        return self::fail($http, (string) $body, \common\components\i18n\Tr::fmt('Портал ответил HTTP {http}: {body}', ['http' => $http, 'body' => mb_strimwidth(trim((string) $body), 0, 300, '…')]));
    }

    /**
     * Файл с закреплённым сертификатом (имя — по хешу содержимого и пользователю ОС, права 0600). Пользователь входит в имя, потому что клиника запускается
     * от разных пользователей (воркер — www-data, ручные команды — root): файл одного не читается другим, и общий файл ломал бы отправку.
     */
    private static function caFile(string $pem): ?string
    {
        $uid = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'u';
        $path = rtrim(sys_get_temp_dir(), '/') . '/portal-ca-' . $uid . '-' . substr(hash('sha256', $pem), 0, 24) . '.pem';
        $want = trim($pem) . "\n";
        if (!is_file($path) || @file_get_contents($path) !== $want) {
            $tmp = $path . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, $want) === false) {
                return null;
            }
            @chmod($tmp, 0600);
            if (!@rename($tmp, $path)) {
                @unlink($tmp);

                return null;
            }
        }

        return $path;
    }

    /** Сообщение для администратора по тексту ошибки TLS. */
    public static function explainTls(string $error): string
    {
        if (stripos($error, 'self-signed') !== false || stripos($error, 'self signed') !== false || stripos($error, 'unable to get local issuer') !== false) {
            return ' Сертификат портала не подписан доверенным центром: закрепите его в настройке (поле «Сертификат портала»).';
        }
        if (stripos($error, 'no alternative certificate subject name') !== false || stripos($error, "doesn't match") !== false || stripos($error, 'does not match') !== false || stripos($error, 'certificate subject name') !== false) {
            return ' Имя в адресе портала не совпадает с именем в сертификате: используйте то имя, на которое выписан сертификат, либо (только при закреплённом сертификате) снимите «Проверять имя узла».';
        }
        if (stripos($error, 'expired') !== false) {
            return ' Срок действия сертификата портала истёк.';
        }

        return '';
    }

    private static function fail(int $http, string $body, string $error): array
    {
        $permanent = in_array($http, self::PERMANENT_HTTP, true);
        if ($http === 404 && !is_array(json_decode($body, true))) {
            // 404 не от API портала (HTML-страница веб-сервера или приложения): маршрут /clinicapi не подключён или адрес указывает не туда.
            // Это ошибка настройки, а не «команда некорректна»: после исправления команды должны уйти, поэтому повторяем.
            $permanent = false;
        }

        return ['ok' => false, 'http' => $http, 'body' => $body, 'permanent' => $permanent, 'error' => $error];
    }

    /** Пауза перед повтором, секунд: 10, 20, 40 … до 15 минут. */
    public static function backoff(int $attempts): int
    {
        return min(900, 10 * (2 ** max(0, min(10, $attempts - 1))));
    }
}
