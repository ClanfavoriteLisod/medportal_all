<?php
// namespace frontend\blocks

declare(strict_types=1);

namespace frontend\blocks;

use frontend\components\PatientCard;
use Medportal\Documents\Finder;
use Yii;
use yii\web\View;

/** Вкладка «Документы» (пакет medportal/documents, spec/DOCUMENTS.md): документы пациента, загрузка, видимость пациенту. */
final class DocsBlock extends PatientBlock
{
    /** @var array<int,\Medportal\Documents\Models\Document[]> */
    private array $docs = [];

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
        return self::count(count($this->docs($ctx)));
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_docs', ['patient' => $ctx->patient, 'docs' => $this->docs($ctx), 'ui' => $ctx->ui()]);
    }

    private function docs(PatientCard $ctx): array
    {
        return $this->docs[(int) $ctx->patient->id] ??= Finder::forPatient((int) $ctx->patient->id);
    }
}
