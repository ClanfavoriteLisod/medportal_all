<?php

namespace frontend\modules\patient\controllers;

use common\components\portal\PatientAuth;
use common\models\Document;
use common\models\Study;

/** Головна сторінка кабінету: дослідження пацієнта. Відкликані клінікою не показуються. */
class DefaultController extends SecuredController
{
    public function actionIndex()
    {
        $patient = PatientAuth::current();
        \Medportal\PortalLink\Models\PortalEvent::pageView((int) $patient->id, 'studies');
        $studies = Study::find()->where(['patient_id' => $patient->id, 'status' => ['preparing', 'ready', 'expired']])
            ->orderBy(['study_date' => SORT_DESC, 'created_at' => SORT_DESC])->all();

        return $this->render('index', ['patient' => $patient, 'studies' => $studies, 'docs' => Document::forStudies((int) $patient->id, array_map(static fn ($s) => $s->study_uid, $studies))]);
    }
}
