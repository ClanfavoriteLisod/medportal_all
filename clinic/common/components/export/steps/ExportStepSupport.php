<?php

declare(strict_types=1);

namespace common\components\export\steps;

use common\components\tasks\StepContext;
use common\components\tasks\StepFailed;
use common\models\StudyExport;
use common\models\Task;

/** Общее у шагов выгрузки для описания: выгрузка (результат) задачи. */
final class ExportStepSupport
{
    public static function exportOf(Task $task): ?StudyExport
    {
        if ($task->ref_type !== 'study_export' || !$task->ref_id) {
            return null;
        }

        return StudyExport::findOne((int) $task->ref_id);
    }

    public static function export(StepContext $ctx): StudyExport
    {
        return self::exportOf($ctx->task) ?? throw new StepFailed('Выгрузка этой задачи удалена.');
    }
}
