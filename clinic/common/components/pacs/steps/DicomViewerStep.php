<?php

declare(strict_types=1);

namespace common\components\pacs\steps;

use common\components\pacs\ArchiveViewer;
use common\components\pacs\PacsDownloadService;
use common\components\tasks\StepContext;
use common\components\tasks\TaskStep;
use Yii;

/** Шаг dicom.viewer: браузерный просмотрщик — кадры JPG и VIEWER.html в study_<n>/. Код — ArchiveViewer::build (тот же, что у заданий). */
final class DicomViewerStep implements TaskStep
{
    public function title(): string
    {
        return Yii::t('medadmin', 'Просмотрщик');
    }

    public function queue(): string
    {
        return 'prepare';
    }

    public function run(StepContext $ctx): void
    {
        $dir = DicomStepSupport::studyDir($ctx);
        $ctx->log(DicomStepSupport::guard($ctx, static function () use ($ctx, $dir): string {
            ArchiveViewer::assertReady();

            return (new ArchiveViewer())->build($dir, $dir . '/' . PacsDownloadService::DICOM_SUBDIR, static function (int $done, int $total) use ($ctx): bool {
                $ctx->progress($done, $total);

                return !$ctx->cancelled();
            });
        }));
    }
}
