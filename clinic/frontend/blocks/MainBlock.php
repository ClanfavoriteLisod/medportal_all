<?php
// namespace frontend\blocks

declare(strict_types=1);

namespace frontend\blocks;

use frontend\components\PatientCard;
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
        return self::part($view, '_main', ['branches' => $ctx->branches(), 'cardAdmins' => $ctx->cardAdmins(), 'cards' => $ctx->cards(), 'archiveCards' => $ctx->archiveCards(), 'cardChanges' => \frontend\components\Cabinet::can('patient/feed') ? $ctx->cardChanges() : null, 'events' => $ctx->events(),
            'me' => (int) Yii::$app->user->id, 'patient' => $ctx->patient, 'portalContact' => $ctx->portalContact(), 'primaryCard' => $ctx->primaryCard(), 'ui' => $ctx->ui()]);
    }
}
