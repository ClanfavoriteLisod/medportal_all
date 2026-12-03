<?php

namespace common\components\security;

use Yii;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\base\Event;
use yii\web\User;
use yii\web\UserEvent;

/**
 * После входа в Frontend клиники ведёт мед.администраторов (право accessMedadmin) прямо в их кабинет (/medadmin), если до входа
 * они не открывали конкретную страницу (адрес возврата не сохранён). Для остальных ролей ничего не меняется.
 * Сотрудник без права на Backend (например, мед.администратор), открывший /admin, не видит ни ошибки 403, ни меню: его сразу переводят на основной сайт
 * (мед.администратора — в его кабинет). Во Frontend и Backend при входе сотрудник также сопоставляется с пользователем МИС по логину (если ещё не сопоставлен).
 */
class ClinicLoginRedirect extends Component implements BootstrapInterface
{
    public $target = '/medadmin';

    public function bootstrap($app)
    {
        if (!$app instanceof \yii\web\Application) {
            return;
        }

        // Сотрудник появился/вошёл: сопоставить его с пользователем МИС по логину сразу, не дожидаясь ночной синхронизации справочника
        Event::on(User::class, User::EVENT_AFTER_LOGIN, function (UserEvent $event) {
            try {
                $identity = $event->identity;
                if ($identity !== null) {
                    \common\components\mis\MisUserSyncService::matchUser((int) $identity->getId(), (string) ($identity->username ?? ''));
                }
            } catch (\Throwable $e) {
                Yii::warning('Сопоставление с МИС при входе: ' . $e->getMessage(), 'mis'); // вход из-за этого не должен ломаться
            }
        });

        // Сессия истекла — человек возвращается на ту страницу, где был, а не на главную.
        // 1) Фоновый запрос (живое обновление, AJAX) вошёл первым и получил отказ: Yii не запоминает адрес для таких запросов — берём страницу из Referer.
        // 2) Вход уже состоялся (тихий SSO из JS формы или cookie), а форма входа открыта повторно: Core делает goHome() и теряет адрес возврата — отдаём его сами.
        $app->on(\yii\base\Application::EVENT_BEFORE_ACTION, function (\yii\base\ActionEvent $e) use ($app) {
            $user = $app->user;
            $route = $e->action->controller->id . '/' . $e->action->id;
            if ($user->isGuest) {
                if ($app->request->isAjax && !in_array($e->action->controller->id, ['site'], true) && !$app->session->has($user->returnUrlParam)) {
                    $ref = (string) $app->request->referrer;
                    $host = (string) parse_url($ref, PHP_URL_HOST);
                    if ($host !== '' && $host === parse_url($app->request->hostInfo, PHP_URL_HOST) && !preg_match('#/site/#', $ref)) {
                        $path = (string) parse_url($ref, PHP_URL_PATH) . (($q = (string) parse_url($ref, PHP_URL_QUERY)) !== '' ? '?' . $q : '');
                        if ($path !== '' && $path !== '/') {
                            $user->setReturnUrl($path);
                        }
                    }
                }

                return;
            }
            if (in_array($route, ['site/login', 'site/login-manual', 'site/sso'], true) && $app->request->isGet && $app->session->has($user->returnUrlParam)) {
                $to = $app->session->get($user->returnUrlParam);
                $to = is_array($to) ? (string) \yii\helpers\Url::to($to) : (string) $to;
                $app->session->remove($user->returnUrlParam);
                // Yii хранит адрес возврата абсолютным (https://хост/путь): пускаем свой хост и относительные пути, чужие адреса отбрасываем
                $own = (string) parse_url($app->request->hostInfo, PHP_URL_HOST);
                $host = (string) parse_url($to, PHP_URL_HOST);
                $path = (string) parse_url($to, PHP_URL_PATH);
                $relative = $to !== '' && $to[0] === '/' && !str_starts_with($to, '//');
                if (($relative || ($host !== '' && strcasecmp($host, $own) === 0)) && !preg_match('#/site/(login|login-manual|sso|logout)$#', $path) && $path !== '' && $path !== '/') {
                    $app->response->redirect($to);
                    $e->isValid = false;
                }
            }
        });

        if ($app->id === 'app-backend') {
            $app->on(\yii\base\Application::EVENT_BEFORE_ACTION, function (\yii\base\ActionEvent $e) use ($app) {
                $uid = $app->user->isGuest ? null : (int) $app->user->id;
                $route = $e->action->controller->id . '/' . $e->action->id;
                if ($uid === null || in_array($route, ['site/logout', 'site/error', 'site/set-language'], true) || $app->authManager->checkAccess($uid, 'manageSystem')) {
                    return;
                }
                $to = $app->authManager->checkAccess($uid, 'accessMedadmin') ? $this->target : '/'; // главная сама ведёт в рабочее место
                $app->response->redirect($app->request->hostInfo . $to);
                $e->isValid = false;
            });

            return;
        }

        if ($app->id !== 'app-frontend') {
            return;
        }

        Event::on(User::class, User::EVENT_AFTER_LOGIN, function (UserEvent $event) {
            $user = Yii::$app->user;
            if (Yii::$app->session->has($user->returnUrlParam)) {
                return; // человек шёл на конкретную страницу — туда и вернём
            }
            if (Yii::$app->authManager->checkAccess($event->identity->getId(), 'accessMedadmin')) {
                $user->setReturnUrl([$this->target]);
            } else {
                $mount = \common\components\menu\MedadminMenu::currentMount(); // рабочее место сотрудника (по группе AD)
                if ($mount !== null) {
                    $user->setReturnUrl(['/' . $mount]);
                }
            }
        });
    }
}
