<?php

namespace frontend\modules\clinicapi\controllers;

use common\components\sync\ClinicRequestGuard;
use common\components\sync\CommandApplier;
use common\components\sync\CommandException;
use common\components\sync\PortalCommand;
use Yii;
use yii\web\Controller;
use yii\web\Response;

/**
 * Приём команд клиники: POST /clinicapi/commands (ТЗ Син-2, Син-4). Клиника вызывает портал, портал клинику — никогда.
 * Проверки подлинности — ClinicRequestGuard (метод → ключи → адрес клиники → размер → подпись HMAC и время → одноразовый номер), затем форма команды → применение.
 * Ответы: 200 {ok, status: applied|duplicate}; 401 подпись/время/номер; 403 адрес; 405/413; 422 команда некорректна (повторять бесполезно);
 * 409 пациент ещё не передан (клиника повторит позже); 503 портал не настроен для приёма; 500 — внутренняя ошибка (клиника повторит).
 * Данные пациентов в ответах не выдаются.
 */
class CommandsController extends Controller
{
    public $enableCsrfValidation = false;

    private const MAX_BODY = 262144;

    public function actionIndex()
    {
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->headers->set('Cache-Control', 'no-store');
        $request = Yii::$app->request;
        $denied = ClinicRequestGuard::check($request, self::MAX_BODY);
        if ($denied !== null) {
            return $this->fail($denied[0], $denied[1]);
        }
        $body = $request->getRawBody();
        $data = json_decode($body, true);
        $errors = PortalCommand::validateEnvelope($data);
        if ($errors !== []) {
            return $this->fail(422, 'invalid_command', ['errors' => $errors]);
        }
        try {
            $status = (new CommandApplier())->apply($data);
        } catch (CommandException $e) {
            return $this->fail($e->httpCode, $e->errorCode, ['message' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Yii::error('Команда клиники не применена: ' . $e->getMessage(), 'clinicapi');

            return $this->fail(500, 'internal');
        }

        return ['ok' => true, 'status' => $status];
    }

    private function fail(int $code, string $error, array $extra = []): array
    {
        Yii::$app->response->setStatusCode($code);

        return ['ok' => false, 'error' => $error] + $extra;
    }
}
