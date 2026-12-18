<?php

namespace frontend\controllers;

use Yii;
use Medportal\Core\Frontend\SecuredController;

/**
 * Стартовая страница сайта клиники (адрес «/» и «site/index»). Сотрудник с кабинетом сразу попадает
 * в первый доступный раздел; остальным (например, врачам) показывается общая страница ядра. Доступ — правила SecuredController.
 */
class HomeController extends SecuredController
{
    public function actionIndex()
    {
        $home = \common\components\menu\MedadminMenu::home(); // кабинет сотрудника: первый доступный раздел
        if ($home !== null) {
            return $this->redirect([$home]);
        }

        return $this->render('@frontend/views/site/index');
    }
}
