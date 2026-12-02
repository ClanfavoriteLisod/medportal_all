<?php
// namespace frontend\modules\medadmin\blocks

declare(strict_types=1);

namespace frontend\modules\medadmin\blocks;

use frontend\modules\medadmin\components\PatientCard;
use Yii;
use yii\web\View;

/** Вкладка «От пациента» (модуль upload): видна при включённом приёме или если остались нерассмотренные отправки. */
final class UploadsBlock extends PatientBlock
{
    public function label(): string
    {
        return Yii::t('medadmin', 'От пациента');
    }

    public function route(): ?string
    {
        return 'upload/index';
    }

    /** @param PatientCard $ctx */
    public function visible(object $ctx): bool
    {
        return (bool) Yii::$app->settings->get('upload.enabled') || $ctx->openUploads() > 0;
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
        return self::part($view, '_uploads', ['uploads' => $ctx->uploads(), 'patient' => $ctx->patient]);
    }
}
