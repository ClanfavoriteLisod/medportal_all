<?php
// namespace frontend\modules\api\v1\components

namespace frontend\modules\api\v1\components;

use common\components\api\ApiTokens;
use Yii;
use yii\base\ActionFilter;
use yii\web\ForbiddenHttpException;
use yii\web\UnauthorizedHttpException;

/**
 * Проверка доступа к API: токен из заголовка `Authorization: Bearer …` → сотрудник → право accessMedadmin или accessDoctor.
 * Без токена открыты только вход, вход через домен и обновление токена ($public) и предзапрос CORS (OPTIONS). Правила по ролям отдельных
 * действий — право модуля (AppModule::actions(), интерфейс `api`) или $rules: маршрут `контроллер/действие` (или `контроллер/*`) → права, достаточно любого из них.
 */
class ApiAuth extends ActionFilter
{
    /** @var string[] маршруты без токена */
    public $public = ['auth/login', 'auth/refresh', 'auth/sso', 'auth/sso-error', 'auth/exchange', 'meta/style', 'i18n/index'];

    /** @var array<string,string[]> дополнительные права на маршрут (поверх доступа к API); пусто — достаточно общего */
    public $rules = [];

    /**
     * Маршруты, открытые любому сотруднику с доступом к API (вход, «кто я», описание API). Всё остальное по умолчанию требует `$default` — как последнее
     * правило AccessControl основного портала: контроллер, про который забыли, закрыт, а не открыт.
     *
     * @var string[]
     */
    public $open = ['auth/*', 'meta/*'];

    /** @var string[] права по умолчанию для маршрутов вне `$open`, у которых нет своего правила в `$rules` */
    public $default = ['accessMedadmin'];

    /** Права, дающие доступ к API вообще. */
    public const API_PERMISSIONS = ['accessMedadmin', 'accessDoctor'];

    public function beforeAction($action)
    {
        $request = Yii::$app->request;
        if ($request->isOptions) {
            return true; // предзапрос CORS токена не несёт; ответил фильтр Cors
        }
        $route = $action->controller->id . '/' . $action->id;
        $token = self::bearer();
        $user = $token !== null ? ApiTokens::authenticate($token) : null;
        if ($user !== null) {
            Yii::$app->user->setIdentity($user);
        }
        if (in_array($route, $this->public, true)) {
            return true;
        }
        if ($user === null) {
            throw new UnauthorizedHttpException(Yii::t('medadmin', 'Нужен вход, или токен доступа недействителен.'));
        }
        if (!self::canAny(self::API_PERMISSIONS)) {
            throw new ForbiddenHttpException(Yii::t('medadmin', 'Нет доступа к API.'));
        }
        $modulePermission = \common\modules\ModuleRegistry::actionPermission('api', $route);
        $need = $this->rules[$route] ?? ($modulePermission !== null ? [$modulePermission] : null) ?? $this->rules[$action->controller->id . '/*']
            ?? (in_array($action->controller->id . '/*', $this->open, true) ? null : $this->default);
        if ($need !== null && !self::canAny($need)) {
            throw new ForbiddenHttpException(Yii::t('medadmin', 'Недостаточно прав для этого действия.'));
        }

        return true;
    }

    /** Токен доступа из заголовка Authorization; null — заголовка нет или он другого вида. */
    public static function bearer(): ?string
    {
        $h = Yii::$app->request->getHeaders()->get('Authorization');

        return is_string($h) && preg_match('/^Bearer\s+([0-9a-f]{64})$/i', trim($h), $m) === 1 ? strtolower($m[1]) : null;
    }

    /** У текущего сотрудника есть хотя бы одно из прав. @param string[] $permissions */
    public static function canAny(array $permissions): bool
    {
        foreach ($permissions as $p) {
            if (Yii::$app->user->can($p)) {
                return true;
            }
        }

        return false;
    }
}
