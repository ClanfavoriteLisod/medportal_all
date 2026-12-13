<?php

namespace console\workers;

use common\components\video\VideoPipeline;

/** Видео процедур: убирает с сервера и из облака удалённые записи (обработка записей — шаги задачи «Видео процедуры», воркеры task-video и task-cloud). */
class VideoUploadWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 10;

    public function tick(): void
    {
        $gone = VideoPipeline::nextPurge();
        if ($gone !== null) {
            VideoPipeline::purge($gone);
            fwrite(STDOUT, sprintf("[%s] видео %s удалено: убрано с сервера и из облака\n", date('c'), $gone->uid));
        }
    }
}
