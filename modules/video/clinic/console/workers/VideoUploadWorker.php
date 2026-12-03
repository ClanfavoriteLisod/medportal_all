<?php

namespace console\workers;

use common\components\video\VideoPipeline;

/** Видео процедур, шаг «upload» (spec/MODULES.md, 7.4): выгрузка готового MP4 и обложки в хранилище «Видео процедур»; заодно убирает с сервера и из облака удалённые записи. */
class VideoUploadWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 10;

    /** @var bool */
    private $booted = false;

    public function tick(): void
    {
        if (!$this->booted) {
            VideoPipeline::resetInterrupted('upload'); // прошлый экземпляр остановлен посреди работы — шаг начнётся заново
            $this->booted = true;
        }
        $gone = VideoPipeline::nextPurge();
        if ($gone !== null) {
            VideoPipeline::purge($gone);
            fwrite(STDOUT, sprintf("[%s] видео %s удалено: убрано с сервера и из облака\n", date('c'), $gone->uid));
        }
        $r = VideoPipeline::next('upload');
        if ($r === null) {
            return;
        }
        $status = VideoPipeline::run('upload', $r);
        fwrite(STDOUT, sprintf("[%s] видео %s (пациент %d): upload → %s%s\n", date('c'), $r->uid, $r->patient_id, $status, $r->error ? ' — ' . $r->error : ''));
    }
}
