<?php

declare(strict_types=1);

namespace common\components\archive\steps;

use Medportal\Tasks;
use common\components\mis\CharsetFix;
use common\components\archive\ArchiveUpload;
use common\components\pacs\PermanentFailure;
use common\models\StudyArchive;
use Yii;

/**
 * Шаг archive.upload: архив → хранилище назначения «Архивы исследований» (S3 и т. п.), сверка размера, ключ и срок хранения в архиве.
 * Код — ArchiveUpload::upload (тот же, что у прежнего воркера archive-upload). Передачу на портал делает следующий шаг.
 */
final class ArchiveUploadStep implements Tasks\Step, Tasks\StepUnitsInterface
{
    public function units(): string
    {
        return self::BYTES;
    }

    public function title(): string
    {
        return Yii::t('medadmin', 'Выгрузка');
    }

    public function queue(): string
    {
        return 'cloud';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $a = ArchiveStepSupport::archive($ctx);
        if ($a->upload_status === StudyArchive::UP_DONE && $a->storage_key !== null) {
            $ctx->log('Архив уже в хранилище: ' . $a->storage_key);

            return;
        }
        if ($a->status !== StudyArchive::READY || $a->path === null || !is_file((string) $a->path)) {
            throw new Tasks\StepFailed('Локального файла архива нет (шаг «Упаковка»): повторите задачу.');
        }
        $a->upload_status = StudyArchive::UP_RUNNING;
        $a->upload_attempts = (int) $a->upload_attempts + 1;
        $a->save(false);
        $size = (int) $a->size;
        $ctx->progress(0, $size > 0 ? $size : 100, true);
        try {
            $last = [-1, 0.0];
            ArchiveUpload::upload($a, static function (int $pct) use ($ctx, $a, $size, &$last): void {
                $ctx->progress($size > 0 ? (int) round($size * $pct / 100) : $pct);
                if ($pct !== $last[0] && microtime(true) - $last[1] >= 2.0) {
                    $last = [$pct, microtime(true)];
                    StudyArchive::updateAll(['upload_progress' => $pct], ['id' => $a->id]);
                }
            });
        } catch (\Throwable $e) {
            if (StudyArchive::find()->where(['id' => $a->id])->exists()) {
                $a->upload_status = StudyArchive::UP_PENDING; // ошибку выгрузки ставит шаблон, когда попытки шага кончатся
                $a->upload_error = CharsetFix::scrub(mb_strimwidth($e->getMessage(), 0, 1000, '…'));
                $a->save(false);
            }
            throw $e instanceof PermanentFailure ? new Tasks\StepFailed($e->getMessage()) : $e;
        }
        $ctx->log(sprintf('Выгружено в хранилище «%s»: %s, %.1f МБ%s.', (string) $a->storage_code, (string) $a->storage_key, (int) $a->size / 1048576,
            $a->expires_at !== null ? ', хранится до ' . date('d.m.Y', (int) $a->expires_at) : ''));
    }
}
