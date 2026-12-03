<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use frontend\modules\medadmin\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Кабинет на портале» (модуль cabinet). */
final class PortalBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Кабинет на портале');
    }

    /** Вкладка — тем, кто ведёт кабинеты пациентов (cabinet.manage); у остальных её нет. */
    public function route(): ?string
    {
        return 'cabinet/cabinet-save';
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_portal', ['lockedUntil' => $ctx->lockedUntil(), 'patient' => $ctx->patient, 'shares' => $ctx->shares(), 'pacs' => $ctx->pacs()]);
    }
}
