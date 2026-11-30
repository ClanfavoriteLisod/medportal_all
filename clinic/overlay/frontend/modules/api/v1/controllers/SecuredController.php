<?php
// namespace frontend\modules\api\v1\controllers

namespace frontend\modules\api\v1\controllers;

use frontend\modules\api\v1\components\ApiAuth;
use Yii;
use yii\filters\Cors;
use yii\filters\VerbFilter;
use yii\web\Controller;

/**
 * Базовый контроллер API v1: единственное место правил доступа и verbs (в контроллерах модуля behaviors() не переопределяем).
 * Порядок фильтров важен: сначала CORS (отвечает на предзапрос), затем проверка токена и прав, затем методы запроса.
 * Ответы — через ok() и fail(): {data, meta} и {error:{code,message,fields}}.
 */
abstract class SecuredController extends Controller
{
    public $enableCsrfValidation = false;

    /** @var string размер страницы списков по умолчанию и предел */
    protected const PER_PAGE = 50;
    protected const PER_PAGE_MAX = 100;

    public function behaviors()
    {
        $behaviors = [];
        $origins = \common\components\api\ApiTokens::allowedOrigins();
        if ($origins !== []) {
            $behaviors['cors'] = [
                'class' => Cors::class,
                'cors' => [
                    'Origin' => $origins,
                    'Access-Control-Request-Method' => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'],
                    'Access-Control-Request-Headers' => ['Authorization', 'Content-Type', 'Accept', 'If-None-Match', 'X-View-As', 'X-Language'],
                    'Access-Control-Expose-Headers' => ['ETag'],
                    'Access-Control-Allow-Credentials' => false,
                    'Access-Control-Max-Age' => 3600,
                ],
            ];
        }
        $behaviors['auth'] = [
            'class' => ApiAuth::class,
            // права на отдельные маршруты поверх общего доступа (accessMedadmin или accessDoctor); например:
            // 'admin-x/*' => ['accessMedadmin']. Действия только для администратора добавляются сюда.
            'rules' => [
                'patients/*' => ['accessMedadmin'], // как на основном портале: кабинет мед.администратора — только с этим правом
                'studies/*' => ['accessMedadmin'],
                'live/*' => ['accessMedadmin'],
                'studies/decision' => ['accessMedadmin'],
                'studies/notify' => ['accessMedadmin'],
                'studies/download-link' => ['manageSystem'], // подписанная ссылка на объект в хранилище — проверка скачивания, только IT
                'studies/booklet' => ['accessMedadmin'],
                'studies/booklet-email' => ['accessMedadmin'],
                'studies/reupload' => ['accessMedadmin'],
                'studies/rebuild' => ['accessMedadmin'],
                'studies/archive-delete' => ['manageSystem'], // как в кабинете: удалять архив может только IT
                'shares/*' => ['accessMedadmin'],
                'cabinet/*' => ['accessMedadmin'],
                'activity/*' => ['accessMedadmin'],
                'activity/index' => ['manageSystem'], // журнал портала по всем пациентам — техническая страница, только IT (журналы одного пациента открыты)
                'documents/*' => ['accessMedadmin'],
                'uploads/*' => ['accessMedadmin'],
                'retention/*' => ['accessMedadmin'],
                'pacs-studies/*' => ['accessMedadmin'],
                'jobs/*' => ['manageSystem'], // технические задания PACS — только IT
                'inbox/*' => ['accessMedadmin', 'accessDoctor', 'manageSystem'], // свои уведомления видит любой сотрудник, включая IT
            ],
        ];
        $behaviors['verbs'] = [
            'class' => VerbFilter::class,
            'actions' => [
                'login' => ['post'],
                'refresh' => ['post'],
                'exchange' => ['post'],
                'logout-all' => ['post'],
                'sso' => ['get'],
                'sso-error' => ['get'],
                'logout' => ['post'],
                'me' => ['get'],
                'language' => ['put'],
                'index' => ['get'],
                'view' => ['get'],
                'suggest' => ['get'],
                'recent' => ['get'],
                'filters' => ['get'],
                'opened' => ['post'],
                'progress' => ['get'],
                'ticket' => ['post'],
                'decision' => ['post'],
                'close' => ['post'],
                'credentials' => ['get'],
                'booklet' => ['get'],
                'booklet-email' => ['post'],
                'create' => ['post'],
                'update' => ['patch', 'put'],
                'remove' => ['delete'],
                'password' => ['post'],
                'link' => ['post'],
                'unlock' => ['post'],
                'open' => ['post'],
                'events' => ['get'],
                'file' => ['get'],
                'replace' => ['post'],
                'publish' => ['post'],
                'hide' => ['post'],
                'attach' => ['post'],
                'detach' => ['delete'],
                'patient' => ['get'],
                'notify' => ['post'],
                'download-link' => ['post'],
                'reupload' => ['post'],
                'rebuild' => ['post'],
                'archive-delete' => ['delete'],
                'accept' => ['post'],
                'reject' => ['post'],
                'restore' => ['post'],
                'done' => ['post'],
                'expiry' => ['post'],
                'retry' => ['post'],
                'cancel' => ['post'],
                'archive-retry' => ['post'],
                'upload-retry' => ['post'],
                'jobs' => ['get'],
                'list' => ['get'],
                'count' => ['get'],
                'read' => ['post'],
                'read-all' => ['post'],
                'prefs' => ['get', 'put'],
            ],
        ];

        return $behaviors;
    }

    /**
     * Язык ответов (сообщения сервера, события, подписи): язык из профиля сотрудника — тот же, что на портале;
     * без входа (страница входа) — заголовок X-Language или параметр ?lang.
     */
    public function beforeAction($action)
    {
        if (!parent::beforeAction($action)) {
            return false;
        }
        if (!Yii::$app->user->isGuest) {
            \common\models\User::applyStoredLanguage();
        } else {
            $lang = (string) (Yii::$app->request->headers->get('X-Language') ?: Yii::$app->request->get('lang', ''));
            if (isset(\common\models\User::availableLanguages()[$lang])) {
                Yii::$app->language = $lang;
            }
        }

        return true;
    }

    /**
     * Пациент по ИД; слитая персона заменяется той, в которую слита.
     *
     * @throws \yii\web\NotFoundHttpException
     */
    protected function findPatient(int $id): \common\models\Patient
    {
        for ($i = 0; $i < 10; $i++) {
            $patient = \common\models\Patient::findOne($id);
            if ($patient === null) {
                break;
            }
            if ($patient->merged_into_id === null) {
                return $patient;
            }
            $id = (int) $patient->merged_into_id;
        }
        throw new \yii\web\NotFoundHttpException(Yii::t('medadmin', 'Пациент не найден.'));
    }

    /**
     * Тело запроса как массив. Обычно его разбирает парсер запроса (JSON, форма); если парсер ничего не дал, а в теле JSON (так бывает, когда
     * сервер не передал Content-Type), разбираем сырое тело сами.
     */
    protected function body(): array
    {
        $request = Yii::$app->request;
        $body = $request->getBodyParams();
        if (is_array($body) && $body !== []) {
            return $body;
        }
        $raw = trim((string) $request->getRawBody());
        if ($raw !== '' && ($raw[0] === '{' || $raw[0] === '[')) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return is_array($body) ? $body : [];
    }

    /** Успешный ответ {data, meta}; meta — необязательные сведения (страницы и т. п.). */
    protected function ok($data, array $meta = []): array
    {
        return $meta === [] ? ['data' => $data] : ['data' => $data, 'meta' => $meta];
    }

    /** Ответ-ошибка {error:{code,message,fields}} с кодом состояния HTTP. */
    protected function fail(int $status, string $code, string $message, array $fields = []): array
    {
        Yii::$app->response->statusCode = $status;
        $error = ['code' => $code, 'message' => $message];
        if ($fields !== []) {
            $error['fields'] = $fields;
        }

        return ['error' => $error];
    }

    /** Ошибка действия сервиса (ActionException) → ответ с кодом HTTP: 404 not_found, 422 invalid, 502 upstream_error (портал или PACS), иначе 409 conflict. */
    protected function actionError(\common\components\action\ActionException $e): array
    {
        $codes = [404 => 'not_found', 422 => 'invalid', 502 => 'upstream_error'];

        return $this->fail((int) $e->status, $codes[$e->status] ?? 'conflict', $e->getMessage());
    }

    /** Номер страницы и размер из запроса (page ≥ 1, per_page 1…PER_PAGE_MAX). @return array{0:int,1:int} */
    protected function paging(): array
    {
        $req = Yii::$app->request;

        return [max(1, (int) $req->get('page', 1)), min(self::PER_PAGE_MAX, max(1, (int) $req->get('per_page', self::PER_PAGE)))];
    }
}
