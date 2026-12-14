<?php

namespace common\components\patient;

use Yii;
use yii\web\UnauthorizedHttpException;

/**
 * Доступ к внешним адресам со списком/поиском пациентов (/patients.json, /patients/search).
 * Настройка patient_api.token пуста — открыто всем (как заказано); задана — ключ нужен в заголовке X-Api-Key,
 * в Authorization: Bearer … или в параметре key. strict — ключ обязателен (очередь исследований: пустая настройка закрывает адрес).
 */
final class PatientApiAccess
{
    /** @throws UnauthorizedHttpException */
    public static function require(bool $strict = false): void
    {
        $token = trim((string) Yii::$app->settings->get('patient_api.token'));
        if ($token === '') {
            if ($strict) { // адреса с данными исследований без ключа не открываем
                throw new \yii\web\ForbiddenHttpException('Адрес отключён: задайте ключ доступа patient_api.token в настройках.');
            }

            return;
        }
        $req = Yii::$app->request;
        $given = trim((string) $req->headers->get('X-Api-Key', ''));
        if ($given === '' && preg_match('/^Bearer\s+(.+)$/i', (string) $req->headers->get('Authorization', ''), $m)) {
            $given = trim($m[1]);
        }
        if ($given === '') {
            $given = trim((string) $req->get('key', ''));
        }
        if ($given === '' || !hash_equals($token, $given)) {
            Yii::$app->response->headers->set('WWW-Authenticate', 'Bearer realm="patients"');
            throw new UnauthorizedHttpException('Нужен ключ доступа.');
        }
    }
}
