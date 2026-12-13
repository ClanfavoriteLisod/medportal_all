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
 * Второй этап задания: сжатие скачанных снимков без потерь (JPEG 2000, JPEG-LS или RLE) — после чего задание «ждёт подготовки» (воркер pacs-prepare).
 * Выполняется воркером pacs-compress, не воркером скачивания: приёмник PACS к этому времени уже свободен, а ход сжатия виден отдельно
 * (compress_done из compress_total, объём до и после). Повторный запуск безопасен: уже сжатые файлы пропускаются.
 * Сбой повторяется с паузой (pacs.download_attempts попыток на этот этап); скачанное при этом сохраняется и заново не качается.
 */
class PacsCompressService
{
    /**
     * Выполняет этап для задания; статус перед вызовом — «ждёт сжатия» (или «сжимается», если задание занял воркер).
     * Возвращает итоговый статус задания.
     */
    public function run(PacsDownloadJob $job): string
    {
        $profile = PrepareProfile::of($job); // настройки сжатия — кабинета пациента или выгрузки для описания
        $codec = $profile->codec();
        $job->status = PacsDownloadJob::COMPRESSING;
        $job->compress_attempts = (int) $job->compress_attempts + 1;
        $job->compress_started_at = time();
        $job->compress_finished_at = null;
        $job->compress_retry_after = null;
        $job->compress_engine = 'python';
        $job->compress_done = 0;
        $job->save(false);
        $log = '';
        try {
            $jobDir = (string) $job->dir;
            $dicomDir = $jobDir . '/' . PacsDownloadService::DICOM_SUBDIR;
            if ($jobDir === '' || !is_dir($dicomDir)) {
                throw new PermanentFailure('Нет папки со скачанными файлами (' . $dicomDir . '): скачайте исследование заново.');
            }
            if ($profile->compress()) {
                $log .= $this->compressPython($job, $dicomDir, $codec);
            } else {
                $log .= "Сжатие снимков выключено в профиле «{$profile->id}»: этап пропущен.\n"; // выключили, пока задание ждало
            }
            if ($this->cancelled($job)) {
                return PacsDownloadJob::CANCELLED;
            }
            $job->resetPrepare();
            $job->status = PacsDownloadJob::COMPRESSED; // дальше — воркер pacs-prepare: DICOMDIR и просмотрщик
            $job->error = null;
            $job->compress_retry_after = null;
            $stats = \common\components\files\Dirs::stats($dicomDir);
            $job->files_got = $stats['files'];
            $job->bytes = $stats['bytes'];
        } catch (\Throwable $e) {
            $job->error = CharsetFix::scrub(mb_strimwidth($e->getMessage(), 0, 1000, '…'));
            $max = max(1, (int) Yii::$app->settings->get('pacs.download_attempts'));
            if (!($e instanceof PermanentFailure) && (int) $job->compress_attempts < $max) {
                $job->status = PacsDownloadJob::DOWNLOADED; // вернётся в очередь сжатия после паузы
                $job->compress_retry_after = time() + \common\components\worker\JobLog::retryDelay((int) $job->compress_attempts);
            } else {
                $job->status = PacsDownloadJob::ERROR;
            }
        } finally {
            $job->compress_finished_at = time();
            $job->compress_log = \common\components\worker\JobLog::limit(CharsetFix::scrub($log));
            if ($this->cancelled($job)) {
                $job->status = PacsDownloadJob::CANCELLED; // отменили, пока шло сжатие: отмена главнее результата
                $job->compress_finished_at = null; // этап не завершён
                $job->discardFiles(); // скачанное больше не нужно
            }
            $job->save(false);
        }

        return (string) $job->status;
    }

    /** Задание отменили, пока оно сжималось. */
    private function cancelled(PacsDownloadJob $job): bool
    {
        return (string) PacsDownloadJob::find()->select('status')->where(['id' => $job->id])->scalar() === PacsDownloadJob::CANCELLED;
    }

    /** Сжатие утилитой dicomtools; ход (обработано из всего) пишется в задание не чаще раза в секунду. */
    private function compressPython(PacsDownloadJob $job, string $dicomDir, string $codec): string
    {
        $checked = 0;
        $r = null;
        $log = $this->compressDir($dicomDir, $codec, function (int $done, int $total) use ($job, &$checked): bool {
            PacsDownloadJob::updateAll(['compress_done' => $done, 'compress_total' => $total], ['id' => $job->id]);
            if (time() - $checked >= 5) {
                $checked = time();

                return !$this->cancelled($job);
            }

            return true;
        }, $r);
        if ($r !== null) {
            $job->compress_before = (int) ($r['before'] ?? 0);
            $job->compress_after = (int) ($r['after'] ?? 0);
            $job->compress_total = (int) ($r['converted'] ?? 0) + (int) ($r['kept'] ?? 0) + (int) ($r['skipped'] ?? 0) + (int) ($r['failed'] ?? 0);
            $job->compress_done = $job->compress_total;
        }

        return $log;
    }

    /**
     * Сжать снимки папки без потерь утилитой dicomtools (на месте; уже сжатые пропускаются). Общий код для задания скачивания и шага задачи dicom.compress.
     * $onProgress(обработано, всего): false — остановить (отменили); вызывается не чаще раза в секунду. $result — итог утилиты (before, after, converted…);
     * null — остановили. Возвращает журнал.
     *
     * @param callable(int,int):bool $onProgress
     */
    public function compressDir(string $dicomDir, string $codec, callable $onProgress, ?array &$result = null): string
    {
        $result = null;
        $settings = Yii::$app->settings;
        $root = PacsServer::projectRoot();
        $python = PyDicom::python((string) $settings->get('pacs.python_path'), $root);
        $timeout = max(60, 60 * (int) $settings->get('archive.timeout_min'));
        $argv = PyDicom::commandCompress($python, $dicomDir, $codec, (bool) $settings->get('archive.recompress_verify'), (int) $settings->get('archive.recompress_threads'), $timeout);
        $log = '$ ' . implode(' ', array_map('escapeshellarg', $argv)) . "\n";
        $process = new Process($argv, PyDicom::sourceDir($root), ['PYTHONPATH' => PyDicom::sourceDir($root), 'PYTHONUNBUFFERED' => '1'], null, $timeout + 120);
        $last = 0;
        $stopped = false;
        try {
            $process->run(function (string $type, string $buf) use ($onProgress, &$process, &$last, &$stopped): void {
                if ($type !== Process::OUT) {
                    return;
                }
                foreach (preg_split('/\R/', $buf) ?: [] as $line) {
                    $e = PyDicom::parseLine($line);
                    if ($e === null || $e['event'] !== 'progress' || time() - $last < 1) {
                        continue;
                    }
                    $last = time();
                    if (!$onProgress((int) ($e['done'] ?? 0), (int) ($e['total'] ?? 0)) && !$stopped) {
                        $stopped = true;
                        $process->stop(5);
                    }
                }
            });
        } catch (ProcessTimedOutException $e) {
            throw new \RuntimeException("Сжатие не уложилось в {$timeout} с (archive.timeout_min).");
        }
        $sum = PyDicom::summarize($process->getOutput());
        $err = trim($process->getErrorOutput());
        if ($sum['error'] !== null) {
            throw new \RuntimeException($sum['error']);
        }
        if ($sum['result'] === null) {
            if ($stopped) {
                return $log;
            }
            throw new \RuntimeException('Python-утилита не запустилась или не вернула итог (' . $python . '): ' . mb_strimwidth($err !== '' ? $err : 'нет вывода', 0, 300, '…') . ' Установка окружения: scripts/setup-dicomtools.sh.');
        }
        $r = $sum['result'];
        $result = $r;

        return $log . self::summaryLine('Python, ' . RecompressFormat::codecName($codec), $r) . 'код возврата: ' . $process->getExitCode() . ($err !== '' ? "\n" . mb_strimwidth($err, 0, 600, '…') : '') . "\n";
    }

    /** @param array<string,mixed> $r итог dicomtools compress */
    private static function summaryLine(string $engine, array $r): string
    {
        $mb = static fn (int $b): string => $b >= 1073741824 ? round($b / 1073741824, 2) . ' ГБ' : round($b / 1048576, 1) . ' МБ';
        $s = sprintf('Сжатие без потерь (%s): сжато %d файлов, %s → %s', $engine, (int) $r['converted'], $mb((int) $r['before']), $mb((int) $r['after']));
        if ((int) ($r['kept'] ?? 0) > 0) {
            $s .= ', без выигрыша: ' . (int) $r['kept'];
        }
        if ((int) ($r['skipped'] ?? 0) > 0) {
            $s .= ', не изображения или уже сжаты: ' . (int) $r['skipped'];
        }
        if ((int) ($r['failed'] ?? 0) > 0) {
            $s .= ', не удалось (остались без сжатия): ' . (int) $r['failed'];
        }

        return $s . "\n";
    }
}
