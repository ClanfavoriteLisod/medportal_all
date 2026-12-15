<?php
// namespace frontend\blocks

declare(strict_types=1);

namespace frontend\blocks;

use frontend\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Документы» (пакет medportal/documents, spec/DOCUMENTS.md): документы пациента, загрузка, видимость пациенту. */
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
        return self::count(count($ctx->documents()));
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_docs', ['patient' => $ctx->patient, 'docs' => $ctx->documents(), 'studyLabels' => $ctx->studyLabels(), 'ui' => $ctx->ui()]);
    }
}
