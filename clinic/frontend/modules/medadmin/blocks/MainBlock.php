<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use frontend\modules\medadmin\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Основное» (модуль patient): карточки МИС, администраторы, контакты. */
final class MainBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Основное');
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_main', ['branches' => $ctx->branches(), 'cardAdmins' => $ctx->cardAdmins(), 'cards' => $ctx->cards(), 'events' => $ctx->events(),
            'me' => (int) Yii::$app->user->id, 'patient' => $ctx->patient, 'portalContact' => $ctx->portalContact(), 'primaryCard' => $ctx->primaryCard(), 'ui' => $ctx->ui()]);
    }
}
