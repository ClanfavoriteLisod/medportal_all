<?php
// namespace frontend\blocks

declare(strict_types=1);

namespace frontend\blocks;

use frontend\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «От пациента» (модуль portal_intake, spec/PORTAL-INTAKE.md): видна при включённом приёме или если остались нерассмотренные отправки. */
final class PortalIntakeFileBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'От пациента');
    }

    public function route(): ?string
    {
        return 'portal-intake-file/index';
    }

    /** @param PatientCard $ctx */
    public function visible(object $ctx): bool
    {
        return (bool) Yii::$app->settings->get('portal_intake.file.enabled') || $ctx->openUploads() > 0;
    }

    /** @param PatientCard $ctx */
    public function badge(object $ctx): ?array
    {
        $open = $ctx->openUploads();
        $all = count($ctx->uploads());

        return $open > 0 ? [$open . ' / ' . $all, 'warning'] : self::count($all);
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_intake-files', ['uploads' => $ctx->uploads(), 'patient' => $ctx->patient, 'studyLabels' => $ctx->studyLabels()]);
    }
}
