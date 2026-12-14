<?php

namespace frontend\modules\patient\components;

use common\components\portal\Consent;
use common\components\portal\PatientAuth;
use Yii;
use yii\base\ActionFilter;

/**
 * Доступ в кабинет пациента (ТЗ Б-4: права проверяются на КАЖДОМ запросе): без входа открыта только страница входа; после входа страница входа не нужна;
 * пока пациент не принял согласия — только страница согласий и выход; пока не сменил временный пароль, доступны только смена пароля и выход.
 */
class PatientAccess extends ActionFilter
{
    /** @var string[] маршруты без входа (контроллер/действие) */
    public $public = ['auth/login'];

    /** @var string[] маршруты, открытые всегда (страница ошибки, инструкция для пациента — модуль guide) */
    public $open = ['error/index', 'guide/index'];

    /** @var string[] маршруты входа по ссылке: открыты всегда, в том числе при уже открытом сеансе (ссылка входит под своим пациентом) */
    public $linkRoutes = ['auth/link', 'auth/link-login'];

    /** @var string[] маршруты, доступные до принятия согласий */
    public $beforeConsent = ['consent/index', 'consent/accept', 'auth/logout'];

    /** @var string[] маршруты, доступные до смены временного пароля */
    public $beforePasswordChange = ['auth/change-password', 'auth/logout'];

    public function beforeAction($action)
    {
        $route = $action->controller->id . '/' . $action->id;
        $patient = PatientAuth::current();
        $response = Yii::$app->response;
        if (in_array($route, $this->open, true)) {
            return true; // открыты всегда: и без входа, и при временном пароле, и до согласий
        }
        if (in_array($route, $this->linkRoutes, true)) {
            return true;
        }
        if ($patient === null) {
            if (in_array($route, $this->public, true)) {
                return true;
            }
            $response->redirect(['/patient/auth/login']);

            return false;
        }
        if (in_array($route, $this->public, true)) {
            $response->redirect(['/patient/default/index']);

            return false;
        }
        // временный пароль меняется первым: до смены доступны только смена пароля и выход, согласия идут после неё
        // (иначе страницы согласий и смены пароля бесконечно отправляют друг друга друг к другу)
        // вошедшему по ссылке пароль не нужен (у такого пациента его может не быть вовсе)
        if ($patient->cabinet->mustChangePassword() && !PatientAuth::viaLink()) { // auth.force_password_change
            if (in_array($route, $this->beforePasswordChange, true)) {
                return true;
            }
            $response->redirect(['/patient/auth/change-password']);

            return false;
        }
        // согласия (cookies; использование портала и передача данных в хранилище ЕС/США) нужны до всего остального
        $pending = Consent::pending((int) $patient->id);
        if ($pending && !in_array($route, $this->beforeConsent, true)) {
            $response->redirect(['/patient/consent/index']);

            return false;
        }
        if (!$pending && str_starts_with($route, 'consent/')) {
            $response->redirect(['/patient/default/index']);

            return false;
        }

        return true;
    }
}
