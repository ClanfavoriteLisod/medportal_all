<?php

declare(strict_types=1);

namespace common\components\export\steps;

use Medportal\Tasks;
use common\models\StudyExport;

/** Общее у шагов выгрузки для описания: выгрузка (результат) задачи. */
final class ExportStepSupport
{
    public static function exportOf(Tasks\Models\Task $task): ?StudyExport
    {
        if ($task->ref_type !== 'study_export' || !$task->ref_id) {
            return null;
        }

        return StudyExport::findOne((int) $task->ref_id);
    }

    public static function export(Tasks\StepContext $ctx): StudyExport
    {
        return self::exportOf($ctx->task) ?? throw new Tasks\StepFailed('Выгрузка этой задачи удалена.');
    }
}
