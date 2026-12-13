<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\mis\CharsetFix;
use common\models\PacsDownloadJob;
use common\models\PacsServer;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Yii;

/**
 * Третий этап задания: подготовка к упаковке — DICOMDIR и кадры JPEG для браузерного просмотрщика (VIEWER.html) — после чего задание «скачано»
 * и архив собирает archive-builder. Выполняется воркером pacs-prepare, отдельно от сжатия: у этапов разная нагрузка (сжатие — процессор и диск,
 * отрисовка кадров — процессор и память), разные сбои и разный ход (prepare_done из prepare_total — кадры). Сбой повторяется с паузой
 * (pacs.download_attempts попыток на этап); скачанные и сжатые файлы при этом сохраняются, «Повторить» повторяет только подготовку.
 */
class PacsPrepareService
{
    /**
     * Выполняет этап для задания; статус перед вызовом — «ждёт подготовки» (или «готовится просмотр», если задание занял воркер).
     * Возвращает итоговый статус задания.
     */
    public function run(PacsDownloadJob $job): string
    {
        $job->status = PacsDownloadJob::PREPARING;
        $job->prepare_attempts = (int) $job->prepare_attempts + 1;
        $job->prepare_started_at = time();
        $job->prepare_finished_at = null;
        $job->prepare_retry_after = null;
        $job->prepare_done = 0;
        $job->prepare_total = null;
        $job->save(false);
        $log = '';
        try {
            $jobDir = (string) $job->dir;
            $dicomDir = $jobDir . '/' . PacsDownloadService::DICOM_SUBDIR;
            if ($jobDir === '' || !is_dir($dicomDir)) {
                throw new PermanentFailure('Нет папки со скачанными файлами (' . $dicomDir . '): скачайте исследование заново.');
            }
            $profile = PrepareProfile::of($job);
            $profile->assertTools();

            $last = 0;
            $checked = 0;
            $log .= $this->prepareFiles($jobDir, function (int $done, int $total) use ($job, &$last, &$checked): bool {
                if (time() - $last >= 1) {
                    $last = time();
                    PacsDownloadJob::updateAll(['prepare_done' => $done, 'prepare_total' => $total], ['id' => $job->id]);
                }
                if (time() - $checked >= 5) {
                    $checked = time();
                    if ($this->cancelled($job)) {
                        return false; // отменили: процесс отрисовки останавливается
                    }
                }

                return true;
            }, $profile);
            if ($this->cancelled($job)) {
                return PacsDownloadJob::CANCELLED;
            }
            $job->status = PacsDownloadJob::DONE;
            $job->error = null;
            $job->prepare_retry_after = null;
            $stats = \common\components\files\Dirs::stats($dicomDir);
            $job->files_got = $stats['files'];
            $job->bytes = $stats['bytes'];
        } catch (\Throwable $e) {
            $job->error = CharsetFix::scrub(mb_strimwidth($e->getMessage(), 0, 1000, '…'));
            $max = max(1, (int) Yii::$app->settings->get('pacs.download_attempts'));
            if (!($e instanceof PermanentFailure) && (int) $job->prepare_attempts < $max) {
                $job->status = PacsDownloadJob::COMPRESSED; // вернётся в очередь подготовки после паузы
                $job->prepare_retry_after = time() + \common\components\worker\JobLog::retryDelay((int) $job->prepare_attempts);
            } else {
                $job->status = PacsDownloadJob::ERROR;
            }
        } finally {
            $job->prepare_finished_at = time();
            $job->prepare_log = \common\components\worker\JobLog::limit(CharsetFix::scrub($log));
            if ($this->cancelled($job)) {
                $job->status = PacsDownloadJob::CANCELLED; // отменили, пока шла подготовка: отмена главнее результата
                $job->prepare_finished_at = null; // этап не завершён
                $job->discardFiles(); // скачанное больше не нужно
            }
            $job->save(false);
        }

        return (string) $job->status;
    }

    /** Задание отменили, пока оно готовилось. */
    private function cancelled(PacsDownloadJob $job): bool
    {
        return (string) PacsDownloadJob::find()->select('status')->where(['id' => $job->id])->scalar() === PacsDownloadJob::CANCELLED;
    }

    /**
     * Подготовка папки скачанного (и, если включено, сжатого) исследования по профилю задания (PrepareProfile): DICOMDIR по файлам (можно пропустить),
     * затем браузерный просмотрщик (VIEWER.html и кадры) или никакого. Без профиля — профиль кабинета пациента (archive.*).
     * $onProgress(done, total): bool — ход подготовки кадров;
     * false — остановить (задание отменили). Возвращает журнал.
     */
    public function prepareFiles(string $jobDir, ?callable $onProgress = null, ?PrepareProfile $profile = null): string
    {
        $profile ??= PrepareProfile::byId(PrepareProfile::PORTAL);
        if ($profile->dicomdir) {
            $log = $this->makeDicomdir($jobDir);
        } else {
            @unlink($jobDir . '/DICOMDIR'); // остался от прежней подготовки при выключенной настройке — в архив не кладём
            $log = "DICOMDIR пропущен: выключен в настройках профиля «{$profile->id}».\n";
        }
        if ($profile->viewer) {
            $log .= (new ArchiveViewer())->build($jobDir, $jobDir . '/' . PacsDownloadService::DICOM_SUBDIR, $onProgress);
        }

        return $log;
    }

    /** DICOMDIR средствами Python (dicomtools dicomdir), ссылки в нём относительные к папке задания. @return string журнал */
    private function makeDicomdir(string $jobDir): string
    {
        $root = PacsServer::projectRoot();
        $python = PyDicom::python((string) Yii::$app->settings->get('pacs.python_path'), $root);
        $argv = PyDicom::commandDicomdir($python, $jobDir . '/' . PacsDownloadService::DICOM_SUBDIR, $jobDir . '/DICOMDIR');
        $log = '$ ' . implode(' ', array_map('escapeshellarg', $argv)) . "\n";
        $p = new Process($argv, PyDicom::sourceDir($root), ['PYTHONPATH' => PyDicom::sourceDir($root), 'PYTHONUNBUFFERED' => '1'], null, 900);
        try {
            $p->run();
        } catch (ProcessTimedOutException $e) {
            throw new PermanentFailure('Создание DICOMDIR не уложилось в 900 с.');
        }
        $sum = PyDicom::summarize($p->getOutput());
        if (!$p->isSuccessful() || $sum['result'] === null || !is_file($jobDir . '/DICOMDIR') || filesize($jobDir . '/DICOMDIR') === 0) {
            throw new PermanentFailure('Не удалось создать DICOMDIR (код ' . $p->getExitCode() . '): ' . mb_strimwidth((string) ($sum['error'] ?? trim($p->getErrorOutput())), 0, 300, '…'));
        }
        $r = $sum['result'];
        $log .= sprintf("DICOMDIR (Python): пациентов %d, исследований %d, серий %d, файлов %d, пропущено %d\n", (int) $r['patients'], (int) $r['studies'], (int) $r['series'], (int) $r['files'], (int) $r['skipped']);

        return $log;
    }
}
