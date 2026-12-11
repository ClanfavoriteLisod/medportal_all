<?php

declare(strict_types=1);

namespace common\components\rbac;

use Yii;
use yii\base\Application;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\helpers\Html;
use yii\helpers\Url;

/**
 * Переключатель «Дивитись як» в шапке frontend — только для тех, у кого настоящее право manageSystem (IT).
 * Выбор роли сохраняется в сессии frontend и действует, пока не выбрано «Я сам». Подмена касается проверок прав
 * (меню, страницы, кнопки, доступ к действиям) — данные и действия остаются настоящими, так что в этом режиме можно
 * и выполнить действие от лица роли: переключатель нужен, чтобы проверять, что видит и что может роль.
 * Ограничение: права, завязанные на правила (rule) с параметрами, в этом режиме считаются выданными, если они есть у роли.
 */
class ViewAs extends Component implements BootstrapInterface
{
    public const SESSION_KEY = 'viewAsRole';
    public const POST_KEY = '_view_as';

    private static bool $resolved = false;
    private static ?string $role = null;
    /** @var array<string,array<string,bool>> */
    private static array $sets = [];

    public function bootstrap($app)
    {
        if (!$app instanceof \yii\web\Application || $app->id !== 'app-frontend') {
            return;
        }
        $app->on(Application::EVENT_BEFORE_REQUEST, static function () {
            $req = Yii::$app->request;
            if (!$req->getIsPost() || $req->post(self::POST_KEY) === null || !$req->validateCsrfToken()) {
                return;
            }
            $auth = Yii::$app->authManager;
            $uid = Yii::$app->user->getId();
            if (!$auth instanceof ViewAsAuthManager || $uid === null || !$auth->realCheckAccess($uid, 'manageSystem')) {
                return;
            }
            $role = trim((string) $req->post(self::POST_KEY));
            if ($role === '') {
                Yii::$app->session->remove(self::SESSION_KEY);
            } elseif ($auth->getRole($role) !== null) {
                Yii::$app->session->set(self::SESSION_KEY, $role);
            }
            Yii::$app->response->redirect($req->getUrl())->send(); // та же страница, но уже с правами выбранной роли
            Yii::$app->end();
        });
    }

    /** Роль, очами которой сейчас смотрит IT, или null. */
    public static function activeRole(ViewAsAuthManager $auth): ?string
    {
        if (self::$resolved) {
            return self::$role;
        }
        if (!Yii::$app instanceof \yii\web\Application || Yii::$app->id !== 'app-frontend') {
            return null;
        }
        $uid = Yii::$app->user->getId();
        if ($uid === null) {
            return null; // гость или пользователь ещё входит: не запоминаем, на следующей проверке вопрос повторится
        }
        self::$resolved = true; // до проверок: ниже вызываются права, повторно сюда заходить не нужно
        $role = Yii::$app->session->get(self::SESSION_KEY);
        if (is_string($role) && $role !== '' && $auth->getRole($role) !== null && $auth->realCheckAccess($uid, 'manageSystem')) {
            self::$role = $role;
        }

        return self::$role;
    }

    /** Есть ли у роли право (или вложенная роль) с таким именем — с учётом иерархии. */
    public static function roleHas(ViewAsAuthManager $auth, string $role, string $name): bool
    {
        if (!isset(self::$sets[$role])) {
            $set = array_fill_keys(array_keys($auth->getPermissionsByRole($role)), true);
            $set[$role] = true;
            if (method_exists($auth, 'getChildRoles')) {
                foreach (array_keys($auth->getChildRoles($role)) as $r) {
                    $set[$r] = true;
                }
            }
            self::$sets[$role] = $set;
        }

        return isset(self::$sets[$role][$name]);
    }

    /** HTML переключателя для шапки; у остальных пользователей — пустая строка. */
    public static function switcher(): string
    {
        $auth = Yii::$app->authManager;
        $uid = Yii::$app->user->getId();
        if (!$auth instanceof ViewAsAuthManager || $uid === null || !$auth->realCheckAccess($uid, 'manageSystem')) {
            return '';
        }
        $current = self::activeRole($auth);
        $roles = $auth->getRoles();
        ksort($roles);
        $opts = '<option value="">' . Html::encode(self::tr('— я сам (IT) —')) . '</option>';
        foreach ($roles as $name => $r) {
            $label = $name . ($r->description ? ' — ' . $r->description : '');
            $opts .= '<option value="' . Html::encode($name) . '"' . ($current === $name ? ' selected' : '') . '>' . Html::encode($label) . '</option>';
        }
        $style = 'font-size:12px;padding:1px 6px;border-radius:8px;max-width:15rem;background:transparent;color:inherit;border:1px solid '
            . ($current !== null ? '#e0a800;background:rgba(255,193,7,.18)' : 'rgba(127,127,127,.45)');

        return '<form method="post" action="' . Html::encode(Url::current()) . '" class="d-inline" title="' . Html::encode(self::tr('Смотреть страницы глазами другой роли: разделы, вкладки и кнопки покажутся с её правами. Видит только администратор системы.')) . '">'
            . Html::hiddenInput(Yii::$app->request->csrfParam, Yii::$app->request->getCsrfToken())
            . '<label class="text-muted" style="font-size:12px;margin:0 4px 0 0">' . Html::encode(self::tr('Смотреть как')) . '</label>'
            . '<select name="' . self::POST_KEY . '" onchange="this.form.submit()" style="' . $style . '">' . $opts . '</select></form>&nbsp;·&nbsp;';
    }

    /** Перевод подписи словарём 'medadmin' (есть у клиники); там, где словаря нет, остаётся русский текст. */
    private static function tr(string $text): string
    {
        try {
            return Yii::t('medadmin', $text);
        } catch (\Throwable $e) {
            return $text;
        }
    }
}
