<?php

namespace console\workers;

use common\components\pacs\PacsDownloadService;
use common\models\PacsDownloadJob;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Yii;

/**
 * Воркер сжатия скачанных исследований: берёт задания «ждёт сжатия» и запускает по одному процессу на сжатие
 * (php yii pacs/compress-job). Число одновременных — pacs.compress_jobs (по умолчанию 1: каждое сжатие и так многопроцессное).
 * Приёмники PACS не занимает, поэтому скачивание идёт параллельно со сжатием. Ход (compress_done из compress_total) пишет сам процесс.
 */
class PacsCompressWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 5;

    /** @var array<int,array{process:Process,started:int}> jobId => запущенный процесс */
    private $running = [];

    /** @var bool первый проход после запуска уже был */
    private $booted = false;

    public function tick(): void
    {
        $this->reap();
        $this->requeueStale();
        $limit = max(1, (int) Yii::$app->settings->get('pacs.compress_jobs'));
        while (count($this->running) < $limit) {
            if (!$this->startNext()) {
                break;
            }
        }
    }

    /** Завершённые процессы: если процесс умер, не записав итог, задание возвращается в очередь сжатия. */
    private function reap(): void
    {
        foreach ($this->running as $jobId => $r) {
            if ($r['process']->isRunning()) {
                continue;
            }
            unset($this->running[$jobId]);
            $job = PacsDownloadJob::findOne($jobId);
            if ($job !== null && $job->status === PacsDownloadJob::COMPRESSING) {
                $out = trim($r['process']->getErrorOutput() . ' ' . $r['process']->getOutput());
                $this->fail($job, \common\components\i18n\Tr::fmt('Процесс сжатия завершился аварийно (код {code}). {output}', ['code' => $r['process']->getExitCode(), 'output' => mb_strimwidth($out, 0, 500, '…')]));
            }
        }
    }

    /**
     * «Сжимается» без живого процесса этого воркера: при первом проходе после запуска — сразу (воркер единственный),
     * далее — по истечении максимума времени сжатия.
     */
    private function requeueStale(): void
    {
        $limit = 60 * max(1, (int) Yii::$app->settings->get('archive.timeout_min')) + 600;
        foreach (PacsDownloadJob::find()->where(['status' => PacsDownloadJob::COMPRESSING])->all() as $job) {
            if (isset($this->running[$job->id])) {
                continue;
            }
            if (!$this->booted || (int) $job->compress_started_at < time() - $limit) {
                $this->fail($job, \common\components\i18n\Tr::src('Сжатие было прервано (перезапуск воркера или сбой процесса).'));
            }
        }
        $this->booted = true;
    }

    private function fail(PacsDownloadJob $job, string $message): void
    {
        $max = max(1, (int) Yii::$app->settings->get('pacs.download_attempts'));
        $job->error = $message;
        $job->compress_finished_at = time();
        if ((int) $job->compress_attempts < $max) {
            $job->status = PacsDownloadJob::DOWNLOADED;
            $job->compress_retry_after = time() + \common\components\worker\JobLog::retryDelay((int) $job->compress_attempts);
        } else {
            $job->status = PacsDownloadJob::ERROR;
        }
        $job->save(false);
    }

    private function startNext(): bool
    {
        $job = PacsDownloadJob::find()->where(['status' => PacsDownloadJob::DOWNLOADED])
            ->andWhere(['or', ['compress_retry_after' => null], ['<=', 'compress_retry_after', time()]])
            ->orderBy(['id' => SORT_ASC])->one();
        if ($job === null) {
            return false;
        }
        // задание занимаем атомарно: второй воркер его не возьмёт
        $taken = Yii::$app->db->createCommand()->update(
            PacsDownloadJob::tableName(),
            ['status' => PacsDownloadJob::COMPRESSING, 'compress_started_at' => time(), 'compress_done' => 0],
            ['id' => $job->id, 'status' => PacsDownloadJob::DOWNLOADED]
        )->execute();
        if ($taken !== 1) {
            return true; // задание взял другой — пробуем следующее
        }
        $root = dirname(Yii::getAlias('@common'));
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $process = new Process([$php, $root . '/yii', 'pacs/compress-job', (string) $job->id], $root, null, null, null);
        $process->start();
        $this->running[(int) $job->id] = ['process' => $process, 'started' => time()];
        fwrite(STDOUT, sprintf("[%s] сжатие: задание %d (%s)\n", date('c'), $job->id, $job->study_iuid));

        return true;
    }
}
