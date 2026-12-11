<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\cabinet\CabinetPortalTool;
use common\components\handout\Handout;
use common\models\Patient;
use Yii;
use yii\web\View;

/** Кнопка «Инструкция» в блоке входа карточки пациента (точка cabinet.portal-tool): открывает окно «Печать и отправка» (тип guide). */
final class GuidePortalTool implements CabinetPortalTool
{
    public function render(View $view, Patient $patient): string
    {
        return Handout::button('guide', $patient, [], Yii::t('medadmin', 'Инструкция'), [
            'class' => 'btn btn-outline-secondary btn-sm',
            'title' => Yii::t('medadmin', 'Пошаговая инструкция по порталу пациента: печать, письмо, PDF; язык выбирается на странице предпросмотра'),
        ]);
    }
}
