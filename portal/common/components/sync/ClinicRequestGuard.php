<?php

declare(strict_types=1);

namespace common\components\sync;

use Yii;

/**
 * Проверка подписанного запроса клиники к порталу (общая для /clinicapi/commands и /clinicapi/uploads): метод → ключи настроены → адрес клиники →
 * размер → подпись HMAC и время → одноразовый номер. Возвращает null (запрос подлинный) или [http-код, код ошибки].
 */
final class ClinicRequestGuard
{
    /** @return array{0:int,1:string}|null */
    public static function check(\yii\web\Request $request, int $maxBody): ?array
    {
        if (!$request->isPost) {
            return [405, 'method_not_allowed'];
        }
        $cfg = Yii::$app->params['clinicApi'] ?? [];
        $keys = is_array($cfg['keys'] ?? null) ? $cfg['keys'] : [];
        if ($keys === []) {
            return [503, 'not_configured'];
        }
        $allowed = $cfg['allowedIps'] ?? [];
        if (is_array($allowed) && $allowed !== [] && !in_array($request->getUserIP(), $allowed, true)) {
            return [403, 'forbidden_ip'];
        }
        $body = $request->getRawBody();
        if (strlen($body) > $maxBody) {
            return [413, 'too_large'];
        }
        $h = $request->headers;
        $nonce = (string) $h->get(ClinicSignature::HEADER_NONCE, '');
        $error = ClinicSignature::verify(
            array_map('strval', $keys), (string) $h->get(ClinicSignature::HEADER_KEY, ''), 'POST', (string) parse_url($request->getUrl(), PHP_URL_PATH), $body,
            (string) $h->get(ClinicSignature::HEADER_TIME, ''), $nonce, (string) $h->get(ClinicSignature::HEADER_SIGNATURE, ''), time()
        );
        if ($error !== null) {
            Yii::warning('Запрос клиники отклонён: ' . $error . ' (' . $request->getUserIP() . ')', 'clinicapi');

            return [401, $error];
        }
        if (!NonceStore::consume($nonce, time())) {
            return [401, 'nonce_reused'];
        }

        return null;
    }
}
