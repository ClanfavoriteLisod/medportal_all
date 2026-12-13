<?php

namespace console\workers;

use common\components\pacs\PacsDownloadService;
use common\models\PacsDownloadJob;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Yii;

/**
 * Воркер подготовки скачанных (и сжатых) исследований: берёт задания «ждёт подготовки» и запускает по одному процессу на подготовку
 * (php yii pacs/prepare-job): DICOMDIR, кадры JPEG для браузерного просмотрщика. Число одновременных — pacs.prepare_jobs
 * (по умолчанию 1: отрисовка кадров и так многопроцессная). Приёмники PACS не занимает. Ход (prepare_done из prepare_total — кадры) пишет сам процесс.
 */
class PacsPrepareWorker extends BaseWorker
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
        $limit = max(1, (int) Yii::$app->settings->get('pacs.prepare_jobs'));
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
            if ($job !== null && $job->status === PacsDownloadJob::PREPARING) {
                $out = trim($r['process']->getErrorOutput() . ' ' . $r['process']->getOutput());
                $this->fail($job, \common\components\i18n\Tr::fmt('Процесс подготовки завершился аварийно (код {code}). {output}', ['code' => $r['process']->getExitCode(), 'output' => mb_strimwidth($out, 0, 500, '…')]));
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
        foreach (PacsDownloadJob::find()->where(['status' => PacsDownloadJob::PREPARING])->all() as $job) {
            if (isset($this->running[$job->id])) {
                continue;
            }
            if (!$this->booted || (int) $job->prepare_started_at < time() - $limit) {
                $this->fail($job, \common\components\i18n\Tr::src('Подготовка была прервана (перезапуск воркера или сбой процесса).'));
            }
        }
        $this->booted = true;
    }

    private function fail(PacsDownloadJob $job, string $message): void
    {
        $max = max(1, (int) Yii::$app->settings->get('pacs.download_attempts'));
        $job->error = $message;
        $job->prepare_finished_at = time();
        if ((int) $job->prepare_attempts < $max) {
            $job->status = PacsDownloadJob::COMPRESSED;
            $job->prepare_retry_after = time() + \common\components\worker\JobLog::retryDelay((int) $job->prepare_attempts);
        } else {
            $job->status = PacsDownloadJob::ERROR;
        }
        $job->save(false);
    }

    private function startNext(): bool
    {
        $job = PacsDownloadJob::find()->where(['status' => PacsDownloadJob::COMPRESSED])
            ->andWhere(['or', ['prepare_retry_after' => null], ['<=', 'prepare_retry_after', time()]])
            ->orderBy(['id' => SORT_ASC])->one();
        if ($job === null) {
            return false;
        }
        // задание занимаем атомарно: второй воркер его не возьмёт
        $taken = Yii::$app->db->createCommand()->update(
            PacsDownloadJob::tableName(),
            ['status' => PacsDownloadJob::PREPARING, 'prepare_started_at' => time(), 'prepare_done' => 0],
            ['id' => $job->id, 'status' => PacsDownloadJob::COMPRESSED]
        )->execute();
        if ($taken !== 1) {
            return true; // задание взял другой — пробуем следующее
        }
        $root = dirname(Yii::getAlias('@common'));
        $php = (new PhpExecutableFinder())->find(false) ?: 'php';
        $process = new Process([$php, $root . '/yii', 'pacs/prepare-job', (string) $job->id], $root, null, null, null);
        $process->start();
        $this->running[(int) $job->id] = ['process' => $process, 'started' => time()];
        fwrite(STDOUT, sprintf("[%s] подготовка: задание %d (%s)\n", date('c'), $job->id, $job->study_iuid));

        return true;
    }
}
