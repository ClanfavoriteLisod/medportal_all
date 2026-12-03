<?php

namespace console\workers;

use common\components\video\VideoPipeline;

/** Видео процедур, шаг «prepare» (spec/MODULES.md, 7.4): подготовка для браузера — ffprobe, перенос дорожек или перекодирование (ffmpeg), обложка; занимает процессор, по одной записи. */
class VideoPrepareWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 10;

    /** @var bool */
    private $booted = false;

    public function tick(): void
    {
        if (!$this->booted) {
            VideoPipeline::resetInterrupted('prepare'); // прошлый экземпляр остановлен посреди работы — шаг начнётся заново
            $this->booted = true;
        }
        $r = VideoPipeline::next('prepare');
        if ($r === null) {
            return;
        }
        $status = VideoPipeline::run('prepare', $r);
        fwrite(STDOUT, sprintf("[%s] видео %s (пациент %d): prepare → %s%s\n", date('c'), $r->uid, $r->patient_id, $status, $r->error ? ' — ' . $r->error : ''));
    }
}
