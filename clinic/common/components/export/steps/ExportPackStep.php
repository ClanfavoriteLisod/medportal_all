<?php

declare(strict_types=1);

namespace common\components\export\steps;

use common\components\export\StudyExportArchive;
use common\components\tasks\StepContext;
use common\components\tasks\StepFailed;
use common\components\tasks\TaskStep;
use common\models\StudyExport;
use Yii;

/**
 * Шаг export.pack: архив выгрузки без пароля в out/ папки задачи — папка на исследование с понятным именем («01_2023-12-29_MR_SPINE»).
 * Имя, путь и размер архива — в данные задачи (archive) для шага export.ftp.
 */
final class ExportPackStep implements TaskStep
{
    public function title(): string
    {
        return Yii::t('medadmin', 'Архив');
    }

    public function queue(): string
    {
        return 'archive';
    }

    public function run(StepContext $ctx): void
    {
        $e = ExportStepSupport::export($ctx);
        $byIuid = [];
        foreach ($e->items as $it) {
            $byIuid[(string) $it->study_iuid] = $it;
        }
        $dirs = [];
        foreach ($ctx->items() as $item) {
            $it = $byIuid[(string) $item->study_iuid] ?? throw new StepFailed('Исследование задачи не найдено в выгрузке: ' . $item->label);
            $dir = $ctx->itemDir($item);
            if (!is_dir($dir . '/DICOM')) {
                throw new StepFailed('Нет скачанных файлов исследования ' . $item->label . ': повторите задачу — исследование скачается заново.');
            }
            $dirs[] = [$dir, $it];
        }
        $e->updateAttributes(['status' => StudyExport::PACKING, 'attempts' => (int) $e->attempts + 1]);
        $a = StudyExportArchive::packDirs($e, $dirs, $ctx->outDir(), (string) $ctx->param('format', 'zip'), static fn (int $pct) => $ctx->progress($pct, 100));
        $ctx->log($a['log']);
        $ctx->set('archive', ['file' => $a['file'], 'name' => $a['name'], 'size' => $a['size']]);
    }
}
