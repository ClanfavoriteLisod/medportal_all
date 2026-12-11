<?php

namespace frontend\controllers;

/**
 * Главная сайта клиники (frontend/config/controller-map.php: 'site' => этот класс): мед.администратора и сотрудника рабочего места
 * сразу ведёт в его кабинет, остальным — главная основы. Вход, выход, ошибки — SiteController основы.
 */
class ClinicSiteController extends SiteController
{
    public function actionIndex()
    {
        $mount = \common\components\menu\MedadminMenu::currentMount(); // кабинет мед.администратора или рабочее место сотрудника
        if ($mount !== null) {
            return $this->redirect([$mount === 'medadmin' ? '/medadmin/patient/index' : '/' . $mount . '/default/index']);
        }

        return parent::actionIndex();
    }
}
