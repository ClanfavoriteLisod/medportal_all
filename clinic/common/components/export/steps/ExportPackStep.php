<?php

declare(strict_types=1);

namespace common\components\export\steps;

use Medportal\Tasks;
use common\components\export\StudyExportArchive;
use common\models\StudyExport;
use Yii;

/**
 * Шаг export.pack: архив выгрузки без пароля в out/ папки задачи — папка на исследование с понятным именем («01_2023-12-29_MR_SPINE»).
 * Имя, путь и размер архива — в данные задачи (archive) для шага export.ftp.
 */
final class ExportPackStep implements Tasks\Step, Tasks\StepUnitsInterface
{
    public function units(): string
    {
        return self::PERCENT;
    }

    public function title(): string
    {
        return Yii::t('medadmin', 'Архив');
    }

    public function queue(): string
    {
        return 'archive';
    }

    public function run(Tasks\StepContext $ctx): void
    {
        $e = ExportStepSupport::export($ctx);
        $byIuid = [];
        foreach ($e->items as $it) {
            $byIuid[(string) $it->study_iuid] = $it;
        }
        $dirs = [];
        foreach ($ctx->items() as $item) {
            $it = $byIuid[(string) $item->study_iuid] ?? throw new Tasks\StepFailed('Исследование задачи не найдено в выгрузке: ' . $item->label);
            $dir = $ctx->itemDir($item);
            if (!is_dir($dir . '/DICOM')) {
                throw new Tasks\StepFailed('Нет скачанных файлов исследования ' . $item->label . ': повторите задачу — исследование скачается заново.');
            }
            $dirs[] = [$dir, $it];
        }
        $e->updateAttributes(['status' => StudyExport::PACKING, 'attempts' => (int) $e->attempts + 1]);
        $docs = $ctx->get('docs');
        $a = StudyExportArchive::packDirs($e, $dirs, $ctx->outDir(), (string) $ctx->param('format', 'zip'), static fn (int $pct) => $ctx->progress($pct, 100), is_string($docs) && is_dir($docs) ? $docs : null);
        $ctx->log($a['log']);
        $ctx->set('archive', ['file' => $a['file'], 'name' => $a['name'], 'size' => $a['size']]);
    }
}
