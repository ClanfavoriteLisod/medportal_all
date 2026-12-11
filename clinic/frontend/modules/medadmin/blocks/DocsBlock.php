<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use frontend\modules\medadmin\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Документы» (модуль document). */
final class DocsBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Документы');
    }

    public function route(): ?string
    {
        return 'document/file';
    }

    /** @param PatientCard $ctx */
    public function badge(object $ctx): ?array
    {
        return self::count((int) ($ctx->docs()['total'] ?? 0));
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_docs', ['avail' => $ctx->avail(), 'docs' => $ctx->docs(), 'events' => $ctx->events(), 'patient' => $ctx->patient,
            'studyLabels' => $ctx->studyLabels(), 'ui' => $ctx->ui()]);
    }
}
