<?php

declare(strict_types=1);

namespace common\components\pacs\steps;

use common\components\pacs\PacsPrepareService;
use common\components\tasks\StepContext;
use common\components\tasks\TaskStep;
use Yii;

/** Шаг dicom.dicomdir: оглавление DICOMDIR в study_<n>/ (ссылки относительные). Код — PacsPrepareService::makeDicomdir. */
final class DicomdirStep implements TaskStep
{
    public function title(): string
    {
        return Yii::t('medadmin', 'DICOMDIR');
    }

    public function queue(): string
    {
        return 'prepare';
    }

    public function run(StepContext $ctx): void
    {
        $dir = DicomStepSupport::studyDir($ctx);
        @unlink($dir . '/DICOMDIR');
        $ctx->log(DicomStepSupport::guard($ctx, static fn (): string => (new PacsPrepareService())->makeDicomdir($dir)));
    }
}
