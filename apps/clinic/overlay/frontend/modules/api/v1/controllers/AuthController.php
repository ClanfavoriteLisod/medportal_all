<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use common\components\api\ApiTokens;
use common\models\LoginForm;
use frontend\modules\api\v1\components\ApiAuth;
use frontend\modules\api\v1\resources\UserResource;
use Yii;

/**
 * Вход и токены. POST /auth/login {username, password, device?} → токены и сотрудник; POST /auth/refresh {refresh_token} →
 * новая пара токенов; POST /auth/logout — закрыть этот вход; GET /auth/me — кто я и что мне можно.
 * Пароль проверяет тот же LoginForm, что и вход на сайт (локальные учётки и LDAP), но сессия не создаётся.
 * Вход без пароля через домен (Kerberos): GET /auth/sso?redirect=&state= (адрес закрыт Apache auth_gssapi) → переход на `redirect#code=…&state=…`;
 * POST /auth/exchange {code} → токены. POST /auth/logout-all закрывает все входы сотрудника. Порядок и настройка — docs/API-SSO.md.
 */
class AuthController extends SecuredController
{
    /** Неудачных входов с одного адреса за окно, после чего вход блокируется на остаток окна. */
    private const FAIL_LIMIT = 10;

    /** @var string|null причина отказа последней проверки returnTarget (для сообщения об ошибке) */
    private $targetError;
    private const FAIL_WINDOW = 900;

    public function actionLogin()
    {
        $ip = (string) Yii::$app->request->userIP;
        $key = 'api-login-fail:' . $ip;
        if ((int) Yii::$app->cache->get($key) >= self::FAIL_LIMIT) {
            return $this->fail(429, 'too_many_requests', Yii::t('medadmin', 'Слишком много неудачных попыток входа. Попробуйте через несколько минут.'));
        }
        $body = $this->body();
        $form = new LoginForm(['rememberMe' => false]);
        $form->username = is_string($body['username'] ?? null) ? $body['username'] : '';
        $form->password = is_string($body['password'] ?? null) ? $body['password'] : '';
        if (!$form->login()) {
            Yii::$app->cache->set($key, (int) Yii::$app->cache->get($key) + 1, self::FAIL_WINDOW);
            $errors = $form->getFirstErrors();

            return $this->fail(401, 'invalid_credentials', (string) (reset($errors) ?: Yii::t('medadmin', 'Неверный логин или пароль.')));
        }
        $user = Yii::$app->user->identity;
        if (!ApiAuth::canAny(ApiAuth::API_PERMISSIONS)) {
            return $this->fail(403, 'forbidden', Yii::t('medadmin', 'У этой учётной записи нет доступа к кабинетам.'));
        }
        Yii::$app->cache->delete($key);
        if (random_int(1, 50) === 1) {
            ApiTokens::purge(); // изредка убираем просроченные токены, отдельного расписания не нужно
        }
        $device = is_string($body['device'] ?? null) ? $body['device'] : (string) Yii::$app->request->userAgent;

        return $this->ok(ApiTokens::issue($user, $device, $ip) + ['user' => UserResource::row($user)]);
    }

    /**
     * Вход через домен: сюда браузер приходит полным переходом с SPA; Apache уже проверил Kerberos и передал REMOTE_USER. Дальше — как вход на сайте
     * по SSO (каталог, роли по группам), но вместо сессии выдаётся одноразовый код, и браузер возвращается на SPA. Любая неудача после проверки адреса
     * возвращает на SPA с `#error=…&state=…` (sso_disabled | sso_failed | forbidden) — SPA показывает обычную форму входа.
     */
    public function actionSso()
    {
        if ($this->fromAuthError()) {
            // Yii берёт маршрут из REQUEST_URI, а он при внутреннем переходе остаётся прежним: сюда попадает и страница ошибки 401
            return $this->actionSsoError();
        }
        $req = Yii::$app->request;
        $state = $this->queryParam('state');
        $redirect = $this->queryParam('redirect');
        if (!is_string($state) || !is_string($redirect)) {
            $this->targetError = Yii::t('medadmin', 'параметры redirect и state должны быть строками');
            $target = null;
        } else {
            $target = $this->returnTarget($redirect, $state);
        }
        if ($target === null) {
            return $this->fail(400, 'bad_request', Yii::t('medadmin', 'Неверный адрес возврата: {error}.', ['error' => $this->targetError]));
        }
        if (!(bool) Yii::$app->settings->get('api.sso_enabled') || !LoginForm::isSsoEnabled()) {
            return $this->backWithError($target, $state, 'sso_disabled', Yii::t('medadmin', 'Вход через домен отключён.'));
        }
        $form = new LoginForm(['rememberMe' => false]);
        if (!$form->loginBySso()) {
            $errors = $form->getFirstErrors();

            return $this->backWithError($target, $state, 'sso_failed', (string) (reset($errors) ?: Yii::t('medadmin', 'Не удалось войти через доменную учётную запись.')));
        }
        $user = Yii::$app->user->identity;
        if (!ApiAuth::canAny(ApiAuth::API_PERMISSIONS)) {
            return $this->backWithError($target, $state, 'forbidden', Yii::t('medadmin', 'У этой учётной записи нет доступа к кабинетам.'));
        }
        $code = ApiTokens::issueCode($user, $target['origin']);

        return $this->redirect($target['url'] . '#' . http_build_query(['code' => $code, 'state' => $state]));
    }

    /**
     * Куда Apache отправляет (ErrorDocument 401), когда Kerberos не подтвердил личность. Статус остаётся 401 — иначе браузер, у которого билет есть,
     * не дойдёт до согласования Negotiate; а если билета нет и страница ошибки показана, она сразу возвращает на SPA с `#error=sso_failed`
     * (SPA показывает форму входа). Исходные redirect и state берутся из REDIRECT_QUERY_STRING.
     */
    public function actionSsoError()
    {
        $state = $this->queryParam('state');
        $redirect = $this->queryParam('redirect');
        $target = is_string($state) && is_string($redirect) ? $this->returnTarget($redirect, $state) : null;
        $response = Yii::$app->response;
        $response->statusCode = 401;
        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        if ($target === null) {
            return $this->fail(401, 'unauthorized', Yii::t('medadmin', 'Доменная аутентификация не пройдена.'));
        }
        $url = $target['url'] . '#' . http_build_query(['error' => 'sso_failed', 'error_description' => Yii::t('medadmin', 'Домен не подтвердил личность: откройте приложение с компьютера в домене, по имени, а не по IP.'), 'state' => $state]);
        $response->format = \yii\web\Response::FORMAT_HTML;

        return '<!doctype html><meta charset="utf-8"><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url, ENT_QUOTES) . '">'
            . '<script>location.replace(' . json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) . ');</script>';
    }

    /** Обмен одноразового кода на токены; код действует минуту и один раз, выдан адресу SPA, с которого пришёл запрос. */
    public function actionExchange()
    {
        $ip = (string) Yii::$app->request->userIP;
        $key = 'api-sso-fail:' . $ip;
        if ((int) Yii::$app->cache->get($key) >= self::FAIL_LIMIT) {
            return $this->fail(429, 'too_many_requests', Yii::t('medadmin', 'Слишком много неудачных попыток. Попробуйте через несколько минут.'));
        }
        $body = $this->body();
        $origin = Yii::$app->request->headers->get('Origin');
        $user = is_string($body['code'] ?? null) ? ApiTokens::exchangeCode($body['code'], is_string($origin) ? $origin : null) : null;
        if ($user === null) {
            Yii::$app->cache->set($key, (int) Yii::$app->cache->get($key) + 1, self::FAIL_WINDOW);

            Yii::warning('SSO exchange: ' . ApiTokens::$codeError, __METHOD__);

            return $this->fail(401, 'invalid_code', Yii::t('medadmin', 'Код входа недействителен или просрочен ({reason}): начните вход заново.', ['reason' => ApiTokens::$codeError ?? Yii::t('medadmin', 'код не передан; Content-Type: {type}, тело {n} байт', ['type' => (string) Yii::$app->request->getContentType(), 'n' => strlen((string) Yii::$app->request->getRawBody())])]));
        }
        Yii::$app->user->setIdentity($user);
        if (!ApiAuth::canAny(ApiAuth::API_PERMISSIONS)) {
            return $this->fail(403, 'forbidden', Yii::t('medadmin', 'У этой учётной записи нет доступа к кабинетам.'));
        }
        $device = is_string($body['device'] ?? null) ? $body['device'] : (string) Yii::$app->request->userAgent;

        return $this->ok(ApiTokens::issue($user, $device, $ip, ApiTokens::VIA_SSO) + ['user' => UserResource::row($user)]);
    }

    public function actionLogoutAll()
    {
        return $this->ok(['closed' => ApiTokens::revokeAll((int) Yii::$app->user->id)]);
    }

    public function actionRefresh()
    {
        $body = $this->body();
        $pair = is_string($body['refresh_token'] ?? null) ? ApiTokens::refresh($body['refresh_token']) : null;
        if ($pair === null) {
            return $this->fail(401, 'invalid_refresh_token', Yii::t('medadmin', 'Токен обновления недействителен или просрочен: войдите снова.'));
        }

        return $this->ok($pair);
    }

    public function actionLogout()
    {
        $token = ApiAuth::bearer();
        if ($token !== null) {
            ApiTokens::revokeByAccess($token);
        }

        return $this->ok(['logged_out' => true]);
    }

    /** PUT /auth/language {language} — сменить язык интерфейса (в профиле, общий для портала и SPA). */
    public function actionLanguage()
    {
        $lang = (string) ($this->body()['language'] ?? '');
        if (!isset(\common\models\User::availableLanguages()[$lang])) {
            return $this->fail(422, 'invalid', 'Unsupported language.', ['language' => 'Unsupported language.']);
        }
        $profile = Yii::$app->user->identity->profile;
        $profile->language = $lang;
        if (!$profile->save(false, ['language'])) {
            return $this->fail(422, 'invalid', 'Language was not saved.');
        }
        Yii::$app->language = $lang;

        return $this->ok(UserResource::row(Yii::$app->user->identity));
    }

    public function actionMe()
    {
        return $this->ok(UserResource::row(Yii::$app->user->identity));
    }

    /**
     * Проверка адреса возврата и state: адрес должен быть адресом SPA из api.cors_origins (схема, имя, порт; путь любой).
     *
     * @return array{url:string,origin:string}|null url — без фрагмента
     */
    /**
     * Параметр запроса: из разобранного GET, а если его там нет — из строки запроса, которую Apache не передал в QUERY_STRING. Так бывает при
     * ErrorDocument 401: Apache делает внутренний переход на /api/v1/auth/sso-error, у которого QUERY_STRING пуст, а REQUEST_URI остаётся прежним
     * (с исходным redirect и state); поэтому смотрим ещё REDIRECT_QUERY_STRING и запрос из REQUEST_URI.
     */
    private function queryParam(string $name)
    {
        $value = Yii::$app->request->get($name);
        if ($value !== null && $value !== '') {
            return $value;
        }
        $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $sources = [(string) ($_SERVER['QUERY_STRING'] ?? ''), (string) ($_SERVER['REDIRECT_QUERY_STRING'] ?? ''), strpos($uri, '?') === false ? '' : substr($uri, strpos($uri, '?') + 1)];
        foreach ($sources as $source) {
            parse_str($source, $q);
            if (isset($q[$name]) && $q[$name] !== '') {
                return $q[$name];
            }
        }

        return '';
    }

    /** Запрос пришёл внутренним переходом Apache по ErrorDocument 401 (Kerberos не подтвердил личность)? */
    private function fromAuthError(): bool
    {
        foreach (['REDIRECT_STATUS', 'REDIRECT_REDIRECT_STATUS'] as $key) {
            if ((string) ($_SERVER[$key] ?? '') === '401') {
                return true;
            }
        }

        return false;
    }

    private function returnTarget(string $redirect, string $state): ?array
    {
        $this->targetError = null;
        if (preg_match('/^[A-Za-z0-9_-]{16,128}$/', $state) !== 1) {
            $this->targetError = Yii::t('medadmin', 'параметр state должен быть длиной 16–128 символов: буквы, цифры, «-» и «_» (получена длина {len}; строка запроса на сервере: {q1} / {q2} байт, GET-параметров: {n})', ['len' => strlen($state), 'q1' => strlen((string) ($_SERVER['QUERY_STRING'] ?? '')), 'q2' => strlen((string) ($_SERVER['REDIRECT_QUERY_STRING'] ?? '')), 'n' => count($_GET)]);

            return null;
        }
        $origin = ApiTokens::originOf($redirect);
        if ($origin === null) {
            $this->targetError = Yii::t('medadmin', 'redirect должен быть полным адресом http(s)://хост[:порт]/ без логина и пароля');

            return null;
        }
        if (!in_array($origin, ApiTokens::allowedOrigins(), true)) {
            $this->targetError = Yii::t('medadmin', 'адрес «{origin}» отсутствует в настройке api.cors_origins (сохраните настройку и проверьте адрес, схему и порт)', ['origin' => $origin]);

            return null;
        }
        $hash = strpos($redirect, '#');

        return ['url' => $hash === false ? $redirect : substr($redirect, 0, $hash), 'origin' => $origin];
    }

    /** Вернуть браузер на SPA с ошибкой во фрагменте: #error=…&error_description=…&state=…. */
    private function backWithError(array $target, string $state, string $code, string $message)
    {
        return $this->redirect($target['url'] . '#' . http_build_query(['error' => $code, 'error_description' => $message, 'state' => $state]));
    }
}
