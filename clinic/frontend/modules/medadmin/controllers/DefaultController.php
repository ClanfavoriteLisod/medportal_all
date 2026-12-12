<?php

namespace frontend\modules\medadmin\controllers;

use common\models\Branch;

/**
 * Стартовая страница кабинета мед.администратора. Это заготовка этапа 0: видно подразделения
 * из справочника; список пациентов, исследования и документы добавляются на этапах 1–2.
 */
class DefaultController extends SecuredController
{
    public function actionIndex()
    {
        if (!\Yii::$app->user->can('accessMedadmin')) { // не мед.администратор (эндоскопия…): сразу в первый раздел меню
            $home = \common\components\menu\MedadminMenu::home();
            if ($home !== null) {
                return $this->redirect([$home]);
            }
        }

        return $this->render('index', ['branches' => Branch::allActive()]);
    }
}
