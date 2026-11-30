<?php

namespace frontend\modules\patientapi\controllers;

use common\components\patient\PatientSearch;
use Yii;

/** GET /patients/search — поиск карточек (см. PatientSearch и docs/PATIENT-API.md). */
class SearchController extends SecuredController
{
    public function actionIndex()
    {
        Yii::$app->response->headers->set('Cache-Control', 'no-store');

        return PatientSearch::run(Yii::$app->request->get());
    }
}
