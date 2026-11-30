<?php

namespace common\components\portal;

use common\components\i18n\PortalLang;
use common\components\sync\EventApi;
use common\models\PortalEvent;
use Yii;
use yii\base\BootstrapInterface;
use yii\base\Component;
use yii\web\Application;
use yii\web\Cookie;

/**
 * Язык портала для пациента: украинский (по умолчанию), русский, английский. Выбор — ссылка `?lang=ru-RU` (переключатель в шапке):
 * запоминается в cookie `portal_lang` и, если пациент вошёл, в patient.language; клинике уходит событием notify.prefs
 * (data.language), чтобы письма и SMS шли на том же языке. Порядок: язык пациента → cookie → украинский.
 * Консоль и запросы клиники (clinicapi) к языку не привязаны.
 */
class PortalLanguage extends Component implements BootstrapInterface
{
    public const COOKIE = 'portal_lang';

    public function bootstrap($app)
    {
        if ($app instanceof Application) {
            $app->on(Application::EVENT_BEFORE_REQUEST, [$this, 'apply']);
        }
    }

    public function apply(): void
    {
        $req = Yii::$app->request;
        if (str_starts_with(ltrim($req->pathInfo, '/'), 'clinicapi')) {
            return;
        }
        $cookie = PortalLang::normalize((string) $req->cookies->getValue(self::COOKIE, ''));
        $session = Yii::$app->session;
        $patient = ($session->getIsActive() || $req->cookies->has($session->getName())) ? PatientAuth::current() : null;
        $want = $req->isGet ? PortalLang::normalize((string) $req->get('lang')) : null;
        if ($want !== null) {
            $this->remember($want);
            if ($patient !== null) {
                self::save($patient, $want);
            }
            $this->redirectClean($want);
        }
        $stored = $patient !== null ? PortalLang::normalize((string) $patient->language) : null;
        if ($patient !== null && $stored === null && $cookie !== null) {
            self::save($patient, $cookie); // язык, выбранный до входа, становится языком пациента
            $stored = $cookie;
        }
        Yii::$app->language = $stored ?? $cookie ?? PortalLang::DEFAULT;
    }

    /** Сохранить язык пациента и сообщить клинике (письма и SMS пойдут на нём). */
    public static function save(\common\models\Patient $patient, string $lang): void
    {
        if ((string) $patient->language === $lang) {
            return;
        }
        $patient->updateAttributes(['language' => $lang, 'updated_at' => time()]);
        PortalEvent::action(EventApi::TYPE_NOTIFY_PREFS, (int) $patient->id, null, ['sms' => (bool) $patient->sms_enabled, 'email' => (bool) $patient->email_enabled, 'language' => $lang]);
    }

    private function remember(string $lang): void
    {
        $req = Yii::$app->request;
        Yii::$app->response->cookies->add(new Cookie([
            'name' => self::COOKIE, 'value' => $lang, 'expire' => time() + 365 * 86400, 'path' => '/',
            'httpOnly' => true, 'secure' => $req->isSecureConnection, 'sameSite' => Cookie::SAME_SITE_LAX,
        ]));
    }

    /** Возврат на ту же страницу без параметра lang (остальные параметры сохраняются; перенаправление только на свой путь). */
    private function redirectClean(string $lang): void
    {
        $req = Yii::$app->request;
        $path = '/' . ltrim((string) parse_url($req->url, PHP_URL_PATH), '/');
        $query = $req->getQueryParams();
        unset($query['lang']);
        $url = $path . ($query !== [] ? '?' . http_build_query($query) : '');
        Yii::$app->language = $lang;
        Yii::$app->response->redirect($url)->send();
        Yii::$app->end();
    }
}
