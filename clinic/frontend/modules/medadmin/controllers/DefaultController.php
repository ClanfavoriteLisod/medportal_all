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
        if ($this->module->workplace !== null) { // рабочее место: сразу в первый раздел своего меню
            $first = \common\components\menu\MedadminMenu::items($this->module->workplace)[0] ?? null;
            if ($first !== null) {
                return $this->redirect(['/' . $first['route']]);
            }
        }

        return $this->render('index', ['branches' => Branch::allActive()]);
    }
}
