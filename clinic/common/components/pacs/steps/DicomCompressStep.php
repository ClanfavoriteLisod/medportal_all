<?php

declare(strict_types=1);

namespace common\components\pacs\steps;

use common\components\pacs\PacsCompressService;
use common\components\pacs\PacsDownloadService;
use common\components\pacs\RecompressFormat;
use common\components\tasks\StepContext;
use common\components\tasks\StepFailed;
use common\components\tasks\TaskStep;
use Yii;

/**
 * Шаг dicom.compress: сжать снимки study_<n>/DICOM без потерь на месте. Формат — из настроек задачи (params.recompress, снимок при создании).
 * Код сжатия — PacsCompressService::compressDir (тот же, что у заданий). Повтор безопасен: уже сжатые файлы пропускаются.
 */
final class DicomCompressStep implements TaskStep
{
    public function title(): string
    {
        return Yii::t('medadmin', 'Сжатие');
    }

    public function queue(): string
    {
        return 'compress';
    }

    public function run(StepContext $ctx): void
    {
        $dir = DicomStepSupport::studyDir($ctx);
        $codec = RecompressFormat::codec((string) $ctx->param('recompress', ''));
        if ($codec === null) {
            $ctx->log('Сжатие выключено в настройках задачи: шаг пропущен.');

            return;
        }
        $result = null;
        $log = DicomStepSupport::guard($ctx, static function () use ($ctx, $dir, $codec, &$result): string {
            return (new PacsCompressService())->compressDir($dir . '/' . PacsDownloadService::DICOM_SUBDIR, $codec, static function (int $done, int $total) use ($ctx): bool {
                $ctx->progress($done, $total);

                return !$ctx->cancelled();
            }, $result);
        });
        $ctx->log($log);
        if ($result === null) {
            throw new StepFailed('Утилита сжатия не вернула итог.');
        }
        $total = (int) ($result['converted'] ?? 0) + (int) ($result['kept'] ?? 0) + (int) ($result['skipped'] ?? 0) + (int) ($result['failed'] ?? 0);
        $ctx->progress($total, $total, true);
    }
}
