<?php

declare(strict_types=1);

namespace common\components\archive\steps;

use Medportal\Tasks;
use common\components\mis\CharsetFix;
use common\components\archive\ArchivePack;
use common\components\pacs\ArchivePackerException;
use common\components\pacs\PacsDownload;
use common\components\pacs\PermanentFailure;
use common\models\StudyArchive;
use Yii;

/**
 * Шаг archive.pack: папка исследования задачи (DICOM, DICOMDIR, VIEWER.html …) → ZIP с паролем архива в каталоге архивов, проверка `7z t`,
 * папка исследования удаляется. Код упаковки — ArchivePack::pack (тот же, что у прежнего воркера archive-builder).
 */
final class ArchivePackStep implements Tasks\Step, Tasks\StepUnitsInterface
{
    public function units(): string
    {
        return self::PERCENT;
    }

    public function title(): string
    {
        return Yii::t('medadmin', 'Упаковка');
    }

    public function queue(): string
    {
        return 'archive';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $a = ArchiveStepSupport::archive($ctx);
        if ($a->status === StudyArchive::READY && $a->path !== null && is_file((string) $a->path)) {
            $ctx->log('Архив уже упакован: ' . $a->path);

            return;
        }
        $item = $ctx->items()[0] ?? throw new Tasks\StepFailed('У задачи нет исследования.');
        $dir = $ctx->itemDir($item);
        if (!is_dir($dir . '/' . PacsDownload::DICOM_SUBDIR)) {
            throw new Tasks\StepFailed('Нет скачанных файлов исследования: повторите задачу — исследование скачается заново.');
        }
        $a->status = StudyArchive::RUNNING;
        $a->attempts = (int) $a->attempts + 1;
        $a->started_at = time();
        $a->finished_at = null;
        $a->save(false);
        $file = null;
        $log = '';
        $svc = new ArchivePack();
        try {
            $last = [-1, 0.0];
            $log = $svc->pack($a, $dir, $svc->studyInfo((int) $item->pacs_server_id, (string) $item->study_iuid, $a->patient_id !== null ? (int) $a->patient_id : null), static function (int $pct) use ($ctx, $a, &$last): void {
                $ctx->progress($pct, 100);
                if ($pct !== $last[0] && microtime(true) - $last[1] >= 2.0) {
                    $last = [$pct, microtime(true)];
                    StudyArchive::updateAll(['progress' => $pct], ['id' => $a->id]);
                }
            }, $file);
        } catch (\Throwable $e) {
            if ($e instanceof ArchivePackerException) {
                $log .= $e->log();
            }
            if ($file !== null && is_file($file)) {
                @unlink($file); // неполный архив не оставляем
            }
            if (StudyArchive::find()->where(['id' => $a->id])->exists()) {
                $a->status = StudyArchive::QUEUED; // ошибку архива ставит шаблон, когда попытки шага кончатся
                $a->error = CharsetFix::scrub(mb_strimwidth($e->getMessage(), 0, 1000, '…'));
                $a->finished_at = time();
                $a->save(false);
            }
            $ctx->log($log);
            throw $e instanceof PermanentFailure ? new Tasks\StepFailed($e->getMessage()) : $e;
        }
        $a->finished_at = time();
        $a->log = \common\components\worker\JobLog::limit(CharsetFix::scrub($log), 8000);
        $a->save(false);
        $ctx->log($log);
        $ctx->progress(100, 100, true);
    }
}
