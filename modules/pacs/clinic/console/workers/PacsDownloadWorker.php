<?php

namespace console\workers;

use common\models\PacsDownloadJob;
use common\models\PacsReceiver;
use common\models\PacsServer;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Yii;

/**
 * Воркер скачивания исследований из PACS (ТЗ И-5, И-12, И-13): берёт задания из очереди и запускает их ПАРАЛЛЕЛЬНО —
 * по одному процессу на скачивание. Серверов PACS может быть несколько: у каждого свой список приёмников и свой предел одновременных
 * скачиваний (поле сервера «одновременных скачиваний», но не больше числа его включённых приёмников). Каждое скачивание занимает свой приёмник
 * (AE Title + порт) того сервера, с которого идёт, два скачивания один приёмник не делят. Задание, которому сервер занят, пропускается, и берётся следующее.
 * Каждый процесс скачивает в свою папку задания, проверяет число файлов и сам пишет результат (команда и вывод — в журнал задания).
 */
class PacsDownloadWorker extends BaseWorker
{
    protected $needsDataDisk = true;

    public $defaultInterval = 5;

    /** @var array<int,array{process:Process,receiver:int,server:int,started:int}> jobId => запущенный процесс */
    private $running = [];

    /** @var bool первый проход после запуска уже был */
    private $booted = false;

    public function tick(): void
    {
        $this->reap();
        $this->requeueStale();

        $servers = [];
        foreach (PacsServer::actives() as $srv) {
            $servers[(int) $srv->id] = $srv;
        }
        if ($servers === []) {
            return;
        }
        $jobs = PacsDownloadJob::find()->where(['status' => PacsDownloadJob::QUEUED])
            ->andWhere(['or', ['retry_after' => null], ['<=', 'retry_after', time()]])
            ->orderBy(['id' => SORT_ASC])->limit(200)->all();
        foreach ($jobs as $job) {
            $this->tryStart($job, $servers);
        }
    }

    /** Завершённые процессы: если процесс упал, не записав результат, — освободить приёмник и вернуть задание в очередь/ошибку. */
    private function reap(): void
    {
        foreach ($this->running as $jobId => $r) {
            if ($r['process']->isRunning()) {
                continue;
            }
            unset($this->running[$jobId]);
            PacsReceiver::release($r['receiver'], (int) $jobId);
            $job = PacsDownloadJob::findOne($jobId);
            if ($job !== null && $job->status === PacsDownloadJob::RUNNING) { // процесс умер, не успев записать итог
                $out = trim($r['process']->getErrorOutput() . ' ' . $r['process']->getOutput());
                $this->fail($job, \common\components\i18n\Tr::fmt('Процесс скачивания завершился аварийно (код {code}). {output}', ['code' => $r['process']->getExitCode(), 'output' => mb_strimwidth($out, 0, 500, '…')]));
            }
        }
    }

    /**
     * «Скачивается» без живого процесса этого воркера: при первом проходе после запуска — сразу (предыдущий экземпляр воркера остановлен,
     * блокировка воркера единственная), далее — по истечении максимума ожидания. Приёмник освобождается, задание уходит на повтор.
     */
    private function requeueStale(): void
    {
        $limit = 60 * max(1, (int) Yii::$app->settings->get('pacs.download_timeout_min')) + 300;
        foreach (PacsDownloadJob::find()->where(['status' => PacsDownloadJob::RUNNING])->all() as $job) {
            if (isset($this->running[$job->id])) {
                continue;
            }
            if (!$this->booted || (int) $job->started_at < time() - $limit) {
                if ($job->receiver_id) {
                    PacsReceiver::release((int) $job->receiver_id, (int) $job->id);
                }
                $this->fail($job, \common\components\i18n\Tr::src('Задание было прервано (перезапуск воркера или сбой процесса).'));
            }
        }
        $this->booted = true;
    }

    private function fail(PacsDownloadJob $job, string $message): void
    {
        $max = max(1, (int) Yii::$app->settings->get('pacs.download_attempts'));
        $log = '';
        $job->error = $message;
        $job->finished_at = time();
        if ((int) $job->attempts < $max) {
            $job->status = PacsDownloadJob::QUEUED;
            $job->retry_after = time() + \common\components\pacs\PacsDownloadService::retryDelay((int) $job->attempts);
        } elseif (\common\components\pacs\PacsDownloadService::tryFallback($job, $log)) {
            $job->log = \common\components\pacs\PacsDownloadService::limitLog(trim((string) $job->log . "\n" . $log));
        } else {
            $job->status = PacsDownloadJob::ERROR;
        }
        $job->save(false);
    }

    /** Сервер задания: заданный (если включён), иначе первый по порядку, где исследование есть, иначе первый включённый (дальше — запасной сервер). */
    private function serverFor(PacsDownloadJob $job, array $servers): ?PacsServer
    {
        $sid = (int) $job->pacs_server_id;
        if ($sid > 0 && isset($servers[$sid])) {
            return $servers[$sid];
        }
        $found = \common\components\pacs\PacsStudyFinder::serversWith((string) $job->study_iuid)[0] ?? null;
        $srv = $found ?? reset($servers);
        if (!$srv) {
            return null;
        }
        $job->pacs_server_id = (int) $srv->id;
        $job->updateAttributes(['pacs_server_id' => (int) $srv->id]);

        return $srv;
    }

    /** Запускает скачивание, если у сервера задания есть свободный слот и приёмник; иначе задание остаётся в очереди. */
    private function tryStart(PacsDownloadJob $job, array $servers): void
    {
        $srv = $this->serverFor($job, $servers);
        if ($srv === null) {
            return;
        }
        $sid = (int) $srv->id;
        $limit = min(max(1, (int) $srv->download_threads), PacsReceiver::activeCount($sid));
        $onServer = count(array_filter($this->running, static fn (array $r): bool => $r['server'] === $sid));
        if ($onServer >= $limit) {
            return; // слоты этого сервера заняты — другие задания (других серверов) могут пойти
        }
        $busy = array_column($this->running, 'receiver');
        foreach (PacsReceiver::find()->where(['active' => 1, 'busy_job_id' => null, 'server_id' => $sid])->orderBy('id')->all() as $rcv) {
            if (in_array((int) $rcv->id, $busy, true) || !PacsReceiver::claim((int) $rcv->id, (int) $job->id)) {
                continue;
            }
            // задание занимаем атомарно: второй воркер его не возьмёт
            $taken = Yii::$app->db->createCommand()->update(PacsDownloadJob::tableName(), ['status' => PacsDownloadJob::RUNNING, 'receiver_id' => $rcv->id, 'started_at' => time()], ['id' => $job->id, 'status' => PacsDownloadJob::QUEUED])->execute();
            if ($taken !== 1) {
                PacsReceiver::release((int) $rcv->id);

                return; // задание взял другой воркер
            }
            $root = dirname(Yii::getAlias('@common'));
            $php = (new PhpExecutableFinder())->find(false) ?: 'php';
            $process = new Process([$php, $root . '/yii', 'pacs/download-job', (string) $job->id, (string) $rcv->id], $root, null, null, null);
            $process->start();
            $this->running[(int) $job->id] = ['process' => $process, 'receiver' => (int) $rcv->id, 'server' => $sid, 'started' => time()];
            fwrite(STDOUT, sprintf("[%s] скачивание: задание %d (%s), сервер %s, приёмник %s:%d\n", date('c'), $job->id, $job->study_iuid, $srv->name, $rcv->aet, $rcv->port));

            return;
        }
        // свободных приёмников у сервера нет
    }
}
