<?php

declare(strict_types=1);

namespace common\components\archive\steps;

use Medportal\Tasks;
use common\models\StudyArchive;

/** Общее у шагов архива для портала (archive.*): архив (результат) задачи. */
final class ArchiveStepSupport
{
    public static function archiveOf(Tasks\Models\Task $task): ?StudyArchive
    {
        if ($task->ref_type !== 'study_archive' || !$task->ref_id) {
            return null;
        }

        return StudyArchive::findOne((int) $task->ref_id);
    }

    public static function archive(Tasks\StepContext $ctx): StudyArchive
    {
        return self::archiveOf($ctx->task) ?? throw new Tasks\StepFailed('Архив этой задачи удалён (публикацию отменили или архив создают заново).');
    }
}
