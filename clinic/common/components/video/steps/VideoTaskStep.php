<?php

declare(strict_types=1);

namespace common\components\video\steps;

use Medportal\Tasks;
use common\components\video\VideoPipeline;
use common\models\VideoRecord;

/**
 * Общее у шагов задачи «Видео процедуры»: запись видео задачи и запуск шага VideoPipeline (тот же код, что у прежних воркеров).
 */
abstract class VideoTaskStep implements Tasks\Step, Tasks\StepUnitsInterface
{
    /** Ход шагов видео — проценты (копирование, ffmpeg, выгрузка). */
    public function units(): string
    {
        return self::PERCENT;
    }

    /** Шаг VideoPipeline: copy, prepare, upload. */
    abstract protected function pipelineStep(): string;

    public function run(Tasks\StepContext $ctx): void
    {
        $r = self::record($ctx->task) ?? throw new Tasks\StepFailed('Запись видео этой задачи не найдена.');
        VideoPipeline::runTaskStep($this->pipelineStep(), $r, $ctx);
    }

    public static function record(\Medportal\Tasks\Models\Task $task): ?VideoRecord
    {
        return $task->ref_type === 'video_record' && $task->ref_id ? VideoRecord::findOne((int) $task->ref_id) : null;
    }
}
