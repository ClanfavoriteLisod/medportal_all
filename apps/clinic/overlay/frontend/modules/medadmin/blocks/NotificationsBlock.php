<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use frontend\modules\medadmin\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Уведомления» (модуль notify): SMS и email пациенту. */
final class NotificationsBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Уведомления');
    }

    public function route(): ?string
    {
        return 'patient/feed';
    }

    /** @param PatientCard $ctx */
    public function badge(object $ctx): ?array
    {
        return self::count(count($ctx->notifications()));
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_notifications', ['notifications' => $ctx->notifications()]);
    }
}
