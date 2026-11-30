<?php

namespace frontend\modules\patient;

use yii\base\Module as BaseModule;

/**
 * Кабинет пациента (ТЗ раздел 4): вход по номеру телефона и паролю (П-1), список исследований, скачивание защищённого архива и пароль к нему.
 * Маршруты: /patient/<контроллер>/<действие>; главная страница сайта ведёт сюда. Учётные записи пациентов — своя таблица (patient),
 * не пользователи сотрудников ядра. Все контроллеры модуля наследуют SecuredController (правила доступа живут только там).
 */
class Module extends BaseModule
{
    public $controllerNamespace = 'frontend\modules\patient\controllers';

    public $defaultRoute = 'default';

    public $layout = 'main';

    /**
     * Сеансовая cookie кабинета — SameSite=Strict (вместе с HttpOnly и Secure из настроек проекта): сеанс не уходит со сторонних сайтов.
     * Вход по ссылке этому не мешает: ключ обменивается на сеанс POST-запросом со страницы самого портала.
     */
    public function init()
    {
        parent::init();
        if (session_status() === PHP_SESSION_NONE) {
            @ini_set('session.cookie_samesite', 'Strict');
        }
    }
}
