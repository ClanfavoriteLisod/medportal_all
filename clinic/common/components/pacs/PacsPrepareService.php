<?php

declare(strict_types=1);

namespace common\components\pacs;

use common\components\mis\CharsetFix;
use common\models\PacsDownloadJob;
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
            if ($profile->viewer) {
                ArchiveViewer::assertReady();
            }

            $last = 0;
            $checked = 0;
            $log .= (new PacsDownloadService())->pack($jobDir, function (int $done, int $total) use ($job, &$last, &$checked): bool {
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
            $stats = PacsDownloadService::dirStats($dicomDir);
            $job->files_got = $stats['files'];
            $job->bytes = $stats['bytes'];
        } catch (\Throwable $e) {
            $job->error = CharsetFix::scrub(mb_strimwidth($e->getMessage(), 0, 1000, '…'));
            $max = max(1, (int) Yii::$app->settings->get('pacs.download_attempts'));
            if (!($e instanceof PermanentFailure) && (int) $job->prepare_attempts < $max) {
                $job->status = PacsDownloadJob::COMPRESSED; // вернётся в очередь подготовки после паузы
                $job->prepare_retry_after = time() + PacsDownloadService::retryDelay((int) $job->prepare_attempts);
            } else {
                $job->status = PacsDownloadJob::ERROR;
            }
        } finally {
            $job->prepare_finished_at = time();
            $job->prepare_log = PacsDownloadService::limitLog(CharsetFix::scrub($log));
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
}
