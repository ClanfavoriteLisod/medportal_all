<?php

namespace frontend\controllers;

use Yii;

/**
 * Стартовая страница сайта клиники (адрес «/» и «site/index»). Сотрудник с правом на кабинет мед.администратора сразу попадает
 * в список пациентов; остальным (например, врачам) показывается общая страница ядра. Доступ — правила SecuredController.
 */
class HomeController extends SecuredController
{
    public function actionIndex()
    {
        if (Yii::$app->user->can('accessMedadmin')) {
            return $this->redirect(['/medadmin/patient/index']);
        }

        return $this->render('@frontend/views/site/index');
    }
}
