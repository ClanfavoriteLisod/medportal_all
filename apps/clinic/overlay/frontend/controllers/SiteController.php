<?php

namespace frontend\controllers;

use common\models\LoginForm;
use common\models\User;
use common\models\UserProfile;
use Yii;
use yii\web\BadRequestHttpException;
use yii\web\Response;
use yii\web\ServerErrorHttpException;

/**
 * Главная, логин/логаут Frontend. Наследуется от SecuredController —
 * доступ гостю к error/login открыт правилами базового класса.
 */
class SiteController extends SecuredController
{
    public function actionIndex()
    {
        $mount = \common\components\menu\MedadminMenu::currentMount(); // кабинет мед.администратора или рабочее место сотрудника
        if ($mount !== null) {
            return $this->redirect([$mount === 'medadmin' ? '/medadmin/patient/index' : '/' . $mount . '/default/index']);
        }

        return $this->render('index');
    }

    /** Страница ошибок (errorHandler->errorAction) — доступна всем, включая гостя. */
    public function actionError()
    {
        $exception = Yii::$app->errorHandler->exception;
        if ($exception !== null) {
            return $this->render('error', ['exception' => $exception]);
        }
    }

    public function actionLogin()
    {
        return $this->doLogin(false);
    }

    /**
     * Та же форма входа, но БЕЗ автоматического ухода на SSO — сюда ведёт
     * ErrorDocument 401 у Apache при неудачной Kerberos-проверке
     * (см. настройку Location "/site/sso"). Путь без query string
     * специально: внешний (https://...) ErrorDocument при редиректе
     * теряет "?manual=1", а сам путь передаёт нормально.
     */
    public function actionLoginManual()
    {
        return $this->doLogin(true);
    }

    private function doLogin(bool $skipAutoSso)
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        // Автовход на SSO раньше делался server-side редиректом на /site/sso —
        // но ErrorDocument 401 (нужен, чтобы красиво показать форму при
        // неудаче) ломает сам протокол Negotiate: Apache не умеет отличить
        // ПЕРВЫЙ, обязательный по протоколу 401 (просто приглашение к
        // рукопожатию — браузер САМ должен незаметно повторить запрос с
        // билетом) от настоящего терминального отказа, оба выглядят как
        // один и тот же 401. ErrorDocument перехватывает оба — и браузер
        // никогда не успевает попробовать билет, даже если он валиден.
        //
        // Поэтому автовход теперь делает JS на самой странице (см.
        // login.php) через fetch('/site/sso') — согласование Negotiate
        // происходит ВНУТРИ fetch, прозрачно для браузера, и мы просто
        // смотрим на итоговый результат: удался вход или нет. $skipAutoSso
        // тут используется только чтобы НЕ печатать JS автовхода на
        // странице (после выхода/ошибки — не пытаться сразу же снова).
        $model = new LoginForm();
        if ($model->load(Yii::$app->request->post()) && $model->login()) {
            return $this->goBack(['site/index']);
        }

        $model->password = '';

        return $this->render('login', [
            'model' => $model,
            'ssoEnabled' => LoginForm::isSsoEnabled(),
            'ssoAuto' => LoginForm::isSsoEnabled() && !$skipAutoSso && Yii::$app->get('ldap')->ssoAuto,
        ]);
    }

    /**
     * Вход без пароля. Адрес site/sso на веб-сервере должен быть закрыт
     * Windows/Kerberos-аутентификацией — иначе имя пользователя не придёт.
     */
    public function actionSso()
    {
        if (!Yii::$app->user->isGuest) {
            return $this->goHome();
        }

        // Проверка доступности БЕЗ входа — для кнопки "Войти под доменной
        // учётной записью" на форме логина: кнопка должна показываться,
        // только когда SSO реально может сработать прямо сейчас (браузер
        // передаёт билет), а не всегда, когда включён LDAP. Никакого входа
        // тут не происходит — только смотрим, ответил ли Kerberos.
        if (Yii::$app->request->headers->get('X-Sso-Check') !== null) {
            $ldap = LoginForm::isSsoEnabled() ? Yii::$app->get('ldap') : null;
            $available = $ldap !== null && $ldap->ssoUsername() !== null;
            Yii::$app->response->statusCode = $available ? 200 : 401;

            return $available ? 'sso-available' : 'sso-unavailable';
        }

        $model = new LoginForm();
        if ($model->loginBySso()) {
            return $this->goBack(['site/index']);
        }

        $isProbe = Yii::$app->request->headers->get('X-Sso-Probe') !== null;
        if ($isProbe) {
            // Тихая проверка из JS (см. login.php) — редирект тут не годится:
            // fetch(redirect:'manual') видит редирект как непрозрачный
            // "opaqueredirect" и не может отличить успех от неудачи по одному
            // только факту редиректа, а разбирать заголовок Location у
            // opaque-ответа нельзя. Поэтому неудаче — просто читаемый статус,
            // без редиректа.
            Yii::$app->response->statusCode = 401;

            return 'sso-failed';
        }

        Yii::$app->session->setFlash('error', $model->getFirstError('username') ?: 'Не удалось войти через доменную учётную запись.');

        return $this->redirect(['login-manual']);
    }

    public function actionLogout()
    {
        Yii::$app->user->logout();

        // login-manual: не запускать автовход сразу же заново
        return $this->redirect(['login-manual']);
    }

    /**
     * Переключатель языка в шапке (форма/ссылка на этот же роут с текущей
     * страницы, см. layouts/main.php). Вошедшему — сохраняем в профиль
     * (переживёт выход и новый вход с любого браузера); гостю — только в
     * сессию этого браузера, профиля ещё нет.
     */
    public function actionSetLanguage(string $lang)
    {
        if (!isset(User::availableLanguages()[$lang])) {
            throw new BadRequestHttpException('Unsupported language: ' . $lang);
        }

        Yii::$app->language = $lang;

        if (!Yii::$app->user->isGuest) {
            $user = Yii::$app->user->identity;
            $profile = $user->profile ?? new UserProfile(['user_id' => $user->id]);
            $profile->language = $lang;
            $profile->save();
        } else {
            Yii::$app->session->set('language', $lang);
        }

        return $this->redirect(Yii::$app->request->referrer ?: ['/']);
    }

    /**
     * Переключатель темы в шапке (запрос из JS, см. layouts/main.php).
     * Сохраняет выбор в профиль (БД) — тема одна и та же в любом браузере и
     * после повторного входа; применяется на странице сразу при отрисовке
     * (User::currentTheme()). Только POST (verbs — в SecuredController) с
     * CSRF-токеном. Гостю тема не нужна: страница входа оформлена отдельно.
     */
    public function actionSetTheme()
    {
        $theme = Yii::$app->request->post('theme');
        if (!in_array($theme, UserProfile::themes(), true)) {
            throw new BadRequestHttpException('Unsupported theme');
        }

        $user = Yii::$app->user->identity;
        $profile = $user->profile ?? new UserProfile(['user_id' => $user->id]);
        $profile->theme = $theme;
        if (!$profile->save()) {
            throw new ServerErrorHttpException('Theme was not saved');
        }

        Yii::$app->response->format = Response::FORMAT_JSON;

        return ['theme' => $theme];
    }
}
