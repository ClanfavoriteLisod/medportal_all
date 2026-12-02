<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use frontend\modules\medadmin\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «Загрузки из PACS» (модуль pacs): задания пациента, право pacs.jobs. */
final class DownloadsBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'Загрузки из PACS');
    }

    public function route(): ?string
    {
        return 'download/index';
    }

    /** @param PatientCard $ctx */
    public function badge(object $ctx): ?array
    {
        return self::count(count($ctx->jobs()));
    }

    /** @param PatientCard $ctx */
    public function render(View $view, object $ctx): string
    {
        return self::part($view, '_downloads', ['jobs' => $ctx->jobs(), 'jobArchives' => $ctx->jobArchives(), 'patient' => $ctx->patient, 'studyLabels' => $ctx->studyLabels()]);
    }
}
