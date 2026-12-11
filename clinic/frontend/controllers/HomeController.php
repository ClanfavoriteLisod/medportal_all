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
        $mount = \common\components\menu\MedadminMenu::currentMount(); // кабинет мед.администратора или рабочее место сотрудника
        if ($mount !== null) {
            return $this->redirect([$mount === 'medadmin' ? '/medadmin/patient/index' : '/' . $mount . '/default/index']);
        }

        return $this->render('@frontend/views/site/index');
    }
}
