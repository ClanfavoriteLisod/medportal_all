<?php

namespace frontend\modules\clinicapi\controllers;

use common\components\sync\ClinicRequestGuard;
use common\components\sync\EventApi;
use common\models\PortalEvent;
use Yii;
use yii\web\Controller;
use yii\web\Response;

/**
 * События портала для клиники: POST /clinicapi/events (подпись HMAC, как у команд и отправок). Портал ничего не инициирует — клиника сама
 * приходит и забирает события после последнего полученного номера. Повторный запрос с тем же номером вернёт те же события (идемпотентно).
 */
class EventsController extends Controller
{
    public $enableCsrfValidation = false;

    private const MAX_BODY = 1024;

    public function actionIndex()
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');
        $request = Yii::$app->request;
        $denied = ClinicRequestGuard::check($request, self::MAX_BODY);
        if ($denied !== null) {
            $response->setStatusCode($denied[0]);

            return ['ok' => false, 'error' => $denied[1]];
        }
        $data = json_decode($request->getRawBody(), true);
        $errors = EventApi::validate($data);
        if ($errors !== []) {
            $response->setStatusCode(422);

            return ['ok' => false, 'error' => 'invalid_request', 'errors' => $errors];
        }
        try {
            // клиника подтвердила получение событий до номера after: зашифрованные ключи ссылок из них больше не нужны
            PortalEvent::wipeSealed((int) $data['after']);
        } catch (\Throwable $e) {
            Yii::warning('События: очистка ключей ссылок: ' . $e->getMessage(), 'clinicapi');
        }
        try {
            $rows = PortalEvent::find()->where(['>', 'id', (int) $data['after']])->orderBy(['id' => SORT_ASC])->limit((int) ($data['limit'] ?? EventApi::MAX_LIMIT))->asArray()->all();
        } catch (\Throwable $e) {
            Yii::error('События для клиники: ' . $e->getMessage(), 'clinicapi');
            $response->setStatusCode(500);

            return ['ok' => false, 'error' => 'internal'];
        }

        return ['ok' => true, 'max' => (int) PortalEvent::find()->max('id'), 'items' => array_map(static fn ($r) => ['id' => (int) $r['id'], 'type' => $r['type'], 'patient_id' => (int) $r['patient_id'], 'uid' => $r['uid'], 'at' => (int) $r['created_at']] + (isset($r['data']) && $r['data'] !== '' ? ['data' => json_decode((string) $r['data'], true)] : []), $rows)];
    }
}
