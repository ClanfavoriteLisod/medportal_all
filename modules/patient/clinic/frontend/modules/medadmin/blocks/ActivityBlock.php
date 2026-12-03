<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use frontend\modules\medadmin\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Журнал» (модуль patient): действия сотрудников и пациента, право patient.history. */
final class ActivityBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Журнал');
    }

    public function route(): ?string
    {
        return 'patient/feed';
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_activity', ['feeds' => $ctx->feeds(), 'activity' => $ctx->activity(), 'activityNames' => $ctx->activityNames(),
            'loginFailed24' => $ctx->loginFailed24(), 'patient' => $ctx->patient]);
    }
}
