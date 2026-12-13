<?php

declare(strict_types=1);

namespace common\components\pacs\steps;

use common\components\pacs\PacsDownloadService;
use common\components\pacs\PermanentFailure;
use common\components\tasks\StepCancelled;
use common\components\tasks\StepContext;
use common\components\tasks\StepFailed;

/** Общее у шагов обработки скачанного исследования (dicom.*): папка DICOM шага и перевод сбоев PACS-кода в сбои шага. */
final class DicomStepSupport
{
    /** Папка исследования шага, в которой есть DICOM (скачано шагом pacs.download). */
    public static function studyDir(StepContext $ctx): string
    {
        $dir = $ctx->dir();
        if (!is_dir($dir . '/' . PacsDownloadService::DICOM_SUBDIR)) {
            throw new StepFailed('Нет папки со скачанными файлами (' . $dir . '/' . PacsDownloadService::DICOM_SUBDIR . '): повторите задачу — исследование скачается заново.');
        }

        return $dir;
    }

    /**
     * Выполнить действие: PermanentFailure → StepFailed, отменили во время работы → StepCancelled.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function guard(StepContext $ctx, callable $fn): mixed
    {
        try {
            $r = $fn();
        } catch (PermanentFailure $e) {
            throw new StepFailed($e->getMessage());
        }
        if ($ctx->cancelled()) {
            throw new StepCancelled('Задачу отменили.');
        }

        return $r;
    }
}
