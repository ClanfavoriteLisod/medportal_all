<?php

namespace frontend\modules\medadmin\controllers;

use common\models\Patient;
use yii\web\NotFoundHttpException;

/**
 * Общая основа контроллеров карточки пациента (`PatientController`, `CabinetController`, `StudyController`):
 * поиск пациента по ИД. Права и verbs — в SecuredController модуля; свои `behaviors()` потомки не объявляют.
 */
abstract class PatientBaseController extends SecuredController
{
    /**
     * Находит пациента по ИД; слитая персона ведёт на ту, в которую влилась (цепочка не длиннее 10 звеньев).
     *
     * @throws NotFoundHttpException пациента нет или цепочка слияний оборвана
     */
    protected function findPatient(int $id): Patient
    {
        for ($i = 0; $i < 10; $i++) {
            $patient = Patient::findOne($id);
            if ($patient === null) {
                break;
            }
            if ($patient->merged_into_id === null) {
                return $patient;
            }
            $id = (int) $patient->merged_into_id;
        }
        throw new NotFoundHttpException(Yii::t('medadmin', 'Пациент не найден.'));
    }
}
