<?php
// namespace frontend\modules\api

namespace frontend\modules\api;

use Yii;
use yii\base\Module as BaseModule;
use yii\web\JsonParser;
use yii\web\Response;

/**
 * API кабинетов мед.администратора и врача для SPA-приложений (Angular и подобных): /api/v1/... Версии — подмодули (сейчас v1).
 * Без сессий и CSRF: вход по логину и паролю выдаёт токен доступа и refresh-токен (ApiTokens), дальше — заголовок
 * `Authorization: Bearer <токен>`. Ответы и ошибки — JSON ({data, meta} и {error:{code,message,fields}}).
 * Описание: docs/API.md и docs/openapi.yaml.
 */
class Module extends BaseModule
{
    public $controllerNamespace = 'frontend\modules\api\controllers';

    public function init()
    {
        parent::init();
        $this->modules = ['v1' => ['class' => \frontend\modules\api\v1\Module::class]];

        // API не пользуется сессией и cookie входа: личность задаёт только токен в заголовке
        $user = Yii::$app->user;
        $user->enableSession = false;
        $user->enableAutoLogin = false;
        $request = Yii::$app->request;
        $request->enableCsrfValidation = false;
        $request->enableCookieValidation = false;
        $request->parsers['application/json'] = JsonParser::class;

        // ответ — всегда JSON, в том числе при ошибке (в т.ч. «маршрут не найден»): единый вид ошибки
        $response = Yii::$app->response;
        $response->format = Response::FORMAT_JSON;
        $response->on(Response::EVENT_BEFORE_SEND, [self::class, 'shapeError']);
        $response->on(Response::EVENT_BEFORE_SEND, [self::class, 'corsOnError']);
    }

    /**
     * Ответ с ошибкой, собранный обработчиком исключений, не несёт CORS-заголовков фильтра (обработчик очищает ответ): без них браузер показывает любую
     * ошибку сервера как обрыв связи. Для адресов из api.cors_origins заголовки добавляются здесь, и SPA видит настоящий статус и сообщение.
     */
    public static function corsOnError($event): void
    {
        $response = $event->sender;
        $origin = Yii::$app->request->headers->get('Origin');
        if (!is_string($origin) || $origin === '' || $response->headers->has('Access-Control-Allow-Origin')) {
            return;
        }
        $normalized = \common\components\api\ApiTokens::originOf($origin);
        if ($normalized !== null && in_array($normalized, \common\components\api\ApiTokens::allowedOrigins(), true)) {
            $response->headers->set('Access-Control-Allow-Origin', $origin);
            $response->headers->add('Vary', 'Origin');
            $response->headers->set('Access-Control-Expose-Headers', 'ETag');
        }
    }

    /** Системные исключения Yii (404, 405, 500…) приводятся к виду {error:{code,message}}; свои ответы с ключом error не трогаются. */
    public static function shapeError($event): void
    {
        $response = $event->sender;
        $data = $response->data;
        if ($response->isSuccessful || !is_array($data) || isset($data['error'])) {
            return;
        }
        $response->data = ['error' => ['code' => self::codeFor((int) $response->statusCode), 'message' => (string) ($data['message'] ?? $response->statusText)]];
    }

    private static function codeFor(int $status): string
    {
        return [400 => 'bad_request', 401 => 'unauthorized', 403 => 'forbidden', 404 => 'not_found', 405 => 'method_not_allowed', 422 => 'invalid', 429 => 'too_many_requests'][$status] ?? ($status >= 500 ? 'server_error' : 'error');
    }
}
