<?php

declare(strict_types=1);

namespace common\components\pacs\steps;

use Medportal\Tasks;
use common\components\pacs\PacsDownloadService;
use common\components\pacs\PermanentFailure;

/** Общее у шагов обработки скачанного исследования (dicom.*): папка DICOM шага и перевод сбоев PACS-кода в сбои шага. */
final class DicomStepSupport
{
    /** Папка исследования шага, в которой есть DICOM (скачано шагом pacs.download). */
    public static function studyDir(Tasks\StepContext $ctx): string
    {
        $dir = $ctx->dir();
        if (!is_dir($dir . '/' . PacsDownloadService::DICOM_SUBDIR)) {
            throw new Tasks\StepFailed('Нет папки со скачанными файлами (' . $dir . '/' . PacsDownloadService::DICOM_SUBDIR . '): повторите задачу — исследование скачается заново.');
        }

        return $dir;
    }

    /**
     * Выполнить действие: PermanentFailure → Tasks\StepFailed, отменили во время работы → Tasks\StepCancelled.
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function guard(Tasks\StepContext $ctx, callable $fn): mixed
    {
        try {
            $r = $fn();
        } catch (PermanentFailure $e) {
            throw new Tasks\StepFailed($e->getMessage());
        }
        if ($ctx->cancelled()) {
            throw new Tasks\StepCancelled('Задачу отменили.');
        }

        return $r;
    }
}
