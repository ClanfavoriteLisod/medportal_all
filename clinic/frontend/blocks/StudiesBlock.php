<?php
// namespace frontend\blocks

declare(strict_types=1);

namespace frontend\blocks;

use frontend\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Исследования» (модуль study). */
final class StudiesBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Исследования');
    }

    public function route(): ?string
    {
        return 'patient/study-block';
    }

    /** @param PatientCard $ctx */
    public function badge(object $ctx): ?array
    {
        return self::count(count($ctx->pacs()['studies'] ?? []));
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_studies', ['avail' => $ctx->avail(), 'delivery' => $ctx->delivery(), 'docs' => $ctx->documents(), 'events' => $ctx->events(),
            'pacs' => $ctx->pacs(), 'patient' => $ctx->patient, 'studyLabels' => $ctx->studyLabels(), 'ui' => $ctx->ui()]);
    }
}
