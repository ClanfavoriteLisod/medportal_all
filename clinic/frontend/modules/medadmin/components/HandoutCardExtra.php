<?php

declare(strict_types=1);

namespace frontend\modules\medadmin\components;

use common\components\patient\PatientCardExtra;
use common\components\web\ViewScript;
use common\models\Patient;
use yii\web\View;

/** Окно «Печать и отправка» в карточке пациента (точка patient.card-extra): одно на карточку, открывают его кнопки документов (Handout::button). */
final class HandoutCardExtra implements PatientCardExtra
{
    public function render(View $view, Patient $patient): string
    {
        ViewScript::js($view, '@frontend/modules/medadmin/assets/js/handout.js');

        return $view->render('@frontend/modules/medadmin/views/handout/_window', ['patient' => $patient]);
    }
}
