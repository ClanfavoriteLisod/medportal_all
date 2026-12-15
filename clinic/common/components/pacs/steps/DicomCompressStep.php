<?php

declare(strict_types=1);

namespace common\components\pacs\steps;

use Medportal\Tasks;
use common\components\pacs\PacsCompress;
use common\components\pacs\PacsDownload;
use common\components\pacs\RecompressFormat;
use Yii;

/**
 * Шаг dicom.compress: сжать снимки study_<n>/DICOM без потерь на месте. Формат — из настроек задачи (params.recompress, снимок при создании).
 * Код сжатия — PacsCompress::compressDir (тот же, что у заданий). Повтор безопасен: уже сжатые файлы пропускаются.
 */
final class DicomCompressStep implements Tasks\Step, Tasks\StepUnitsInterface
{
    public function units(): string
    {
        return 'снимков';
    }

    public function title(): string
    {
        return Yii::t('medadmin', 'Сжатие');
    }

    public function queue(): string
    {
        return 'compress';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $dir = DicomStepSupport::studyDir($ctx);
        $codec = RecompressFormat::codec((string) $ctx->param('recompress', ''));
        if ($codec === null) {
            $ctx->log('Сжатие выключено в настройках задачи: шаг пропущен.');

            return;
        }
        $result = null;
        $log = DicomStepSupport::guard($ctx, static function () use ($ctx, $dir, $codec, &$result): string {
            return (new PacsCompress())->compressDir($dir . '/' . PacsDownload::DICOM_SUBDIR, $codec, static function (int $done, int $total) use ($ctx): bool {
                $ctx->progress($done, $total);

                return !$ctx->cancelled();
            }, $result);
        });
        $ctx->log($log);
        if ($result === null) {
            throw new Tasks\StepFailed('Утилита сжатия не вернула итог.');
        }
        $total = (int) ($result['converted'] ?? 0) + (int) ($result['kept'] ?? 0) + (int) ($result['skipped'] ?? 0) + (int) ($result['failed'] ?? 0);
        $ctx->progress($total, $total, true);
    }
}
