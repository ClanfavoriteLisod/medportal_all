<?php

namespace console\workers;

use common\components\video\VideoPipeline;

/** Видео процедур, шаг «copy» (spec/MODULES.md, 7.4): копирование исходника из общей папки на диск данных клиники (быстро, чтобы общую папку можно было переименовывать). */
class VideoCopyWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 5;

    /** @var bool */
    private $booted = false;

    public function tick(): void
    {
        if (!$this->booted) {
            VideoPipeline::resetInterrupted('copy'); // прошлый экземпляр остановлен посреди работы — шаг начнётся заново
            $this->booted = true;
        }
        $r = VideoPipeline::next('copy');
        if ($r === null) {
            return;
        }
        $status = VideoPipeline::run('copy', $r);
        fwrite(STDOUT, sprintf("[%s] видео %s (пациент %d): copy → %s%s\n", date('c'), $r->uid, $r->patient_id, $status, $r->error ? ' — ' . $r->error : ''));
    }
}
