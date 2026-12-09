<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\cabinet\CabinetPortalTool;
use common\models\Patient;
use frontend\modules\medadmin\Module;
use Yii;
use yii\helpers\Html;
use yii\helpers\Url;
use yii\web\View;

/** Кнопка «Инструкция» в блоке входа карточки пациента (точка cabinet.portal-tool): открывается в окне буклета — печать, письмо пациенту или себе. */
final class GuidePortalTool implements CabinetPortalTool
{
    public function render(View $view, Patient $patient): string
    {
        if (!Module::can('guide/print')) {
            return '';
        }

        return Html::a(Yii::t('medadmin', 'Инструкция'), ['guide/print', 'id' => $patient->id], [
            'class' => 'btn btn-outline-secondary btn-sm', 'data-booklet' => '1', 'data-title' => Yii::t('medadmin', 'Инструкция для пациента'),
            'data-mail' => Module::can('guide/email') ? Url::to(['guide/email', 'id' => $patient->id]) : '',
            'title' => Yii::t('medadmin', 'Пошаговая инструкция по порталу пациента: печать, письмо, PDF; язык выбирается на странице предпросмотра'),
        ]);
    }
}
