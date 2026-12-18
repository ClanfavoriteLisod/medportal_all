<?php

namespace frontend\controllers;

use Medportal\Core\Frontend\SiteController;

/**
 * Главная сайта клиники (frontend/config/controller-map.php: 'site' => этот класс): сотрудника с кабинетом
 * сразу ведёт в первый доступный раздел, остальным — главная основы. Вход, выход, ошибки — SiteController основы.
 */
class ClinicSiteController extends SiteController
{
    public function actionIndex()
    {
        $home = \common\components\menu\MedadminMenu::home(); // кабинет сотрудника: первый доступный раздел
        if ($home !== null) {
            return $this->redirect([$home]);
        }

        return parent::actionIndex();
    }
}
