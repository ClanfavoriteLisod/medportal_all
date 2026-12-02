<?php

namespace frontend\modules\share;

use yii\base\Module as BaseModule;

/**
 * «Мини-портал» для другого врача: страница одного исследования (описание, документы, архив и пароль к нему), куда ведёт ссылка, созданная пациентом.
 * Маршруты: /share/open (вход по ссылке), /share (страница исследования). Сеанс получателя отделён от сеанса пациента; к кабинету пациента он доступа не даёт.
 */
class Module extends BaseModule
{
    public $controllerNamespace = 'frontend\modules\share\controllers';

    public $defaultRoute = 'default';

    public $layout = 'main';

    public function init()
    {
        parent::init();
        if (session_status() === PHP_SESSION_NONE) {
            @ini_set('session.cookie_samesite', 'Strict');
        }
    }
}
