<?php

declare(strict_types=1);

namespace common\components\video\steps;

use common\components\tasks\StepContext;
use common\components\tasks\StepFailed;
use common\components\tasks\TaskStep;
use common\components\video\VideoPipeline;
use common\models\VideoRecord;

/**
 * Общее у шагов задачи «Видео процедуры»: запись видео задачи и запуск шага VideoPipeline (тот же код, что у прежних воркеров).
 */
abstract class VideoTaskStep implements TaskStep
{
    /** Шаг VideoPipeline: copy, prepare, upload. */
    abstract protected function pipelineStep(): string;

    public function run(StepContext $ctx): void
    {
        $r = self::record($ctx->task) ?? throw new StepFailed('Запись видео этой задачи не найдена.');
        VideoPipeline::runTaskStep($this->pipelineStep(), $r, $ctx);
    }

    public static function record(\common\models\Task $task): ?VideoRecord
    {
        return $task->ref_type === 'video_record' && $task->ref_id ? VideoRecord::findOne((int) $task->ref_id) : null;
    }
}
