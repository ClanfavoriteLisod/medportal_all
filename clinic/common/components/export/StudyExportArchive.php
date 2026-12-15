<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\files\Dirs;
use common\components\pacs\ArchivePacker;
use common\components\pacs\SevenZip;
use common\models\Patient;
use common\models\StudyExport;
use common\models\StudyExportItem;
use Yii;

/**
 * Архив выгрузки для шага задачи export.pack: папка на исследование (жёсткие ссылки на файлы исследований задачи), упаковка общим упаковщиком
 * (ArchivePacker::packAs, без пароля, формат — study_export.format). Куда отправить архив — не его дело.
 */
final class StudyExportArchive
{
    /**
     * Архив выгрузки из папок исследований задачи (шаг export.pack, spec/TASKS.md): папка на исследование (жёсткие ссылки), упаковка без пароля в $outDir.
     * Имя архива — MOID, дата-время, случайные знаки.
     *
     * @param list<array{0:string,1:StudyExportItem}> $dirs [папка исследования (с DICOM), строка выгрузки] по порядку
     * @param callable(int):void|null $onProgress проценты упаковки
     * @return array{file:string,name:string,size:int,log:string}
     */
    public static function packDirs(StudyExport $e, array $dirs, string $outDir, string $fmt, ?callable $onProgress = null, ?string $docsDir = null): array
    {
        $fmt = $fmt === '7z' ? '7z' : 'zip';
        $name = self::archiveName($e->patient, $fmt);
        $stage = rtrim($outDir, '/') . '/stage';
        $file = rtrim($outDir, '/') . '/' . $name;
        foreach (glob(rtrim($outDir, '/') . '/*.{zip,7z}', GLOB_BRACE) ?: [] as $old) {
            @unlink($old); // архив прошлой попытки
        }
        Dirs::remove($stage);
        $s = Yii::$app->settings;
        try {
            if (!@mkdir($stage, 0775, true) && !is_dir($stage)) {
                throw new \RuntimeException('Не удалось создать папку ' . $stage);
            }
            foreach (array_values($dirs) as $i => [$dir, $it]) {
                Dirs::linkTree($dir, $stage . '/' . self::folderName($it, $i + 1));
            }
            if ($docsDir !== null) {
                Dirs::linkTree($docsDir, $stage . '/' . self::docsFolder());
            }
            $bin = SevenZip::binary((string) $s->get('archive.7z_path')) ?? throw new \RuntimeException('Не найден 7-Zip (7zz, 7z или 7za).');
            $packer = new ArchivePacker($bin, max(60, 60 * (int) $s->get('archive.timeout_min')));
            $log = $packer->packAs($stage, $file, $fmt, 1, 0, '', 'aes256', $onProgress);
        } finally {
            Dirs::remove($stage);
        }
        $size = (int) filesize($file);

        return ['file' => $file, 'name' => $name, 'size' => $size, 'log' => $log . sprintf("Архив %s: %d иссл., %.1f МБ.\n", $name, count($dirs), $size / 1048576)];
    }

    /** Папка документов для врача в архиве — на языке письма. */
    public static function docsFolder(): string
    {
        return ['ru' => 'Документы', 'en' => 'Documents'][(string) Yii::$app->settings->get('study_export.mail_lang')] ?? 'Документи';
    }

    /** Имя архива: MOID, дата-время, случайные знаки — уникально и без ФИО (видно в ссылке). */
    private static function archiveName(Patient $p, string $fmt): string
    {
        $moid = preg_replace('/[^A-Za-z0-9-]+/', '', (string) $p->moid) ?: 'p' . $p->id;

        return $moid . '_' . date('Ymd-His') . '_' . substr(bin2hex(random_bytes(4)), 0, 6) . '.' . $fmt;
    }

    /** Папка исследования в архиве: «01_2026-12-01_CT_Грудная клетка». */
    private static function folderName(StudyExportItem $it, int $n): string
    {
        $date = preg_match('/^(\d{4})-?(\d{2})-?(\d{2})/', (string) $it->study_date, $m) === 1 ? "$m[1]-$m[2]-$m[3]" : 'date';
        $tail = preg_replace('/[^\p{L}\p{N} _.-]+/u', '', str_replace(['\\', '/'], ' ', trim((string) $it->modality . '_' . (string) $it->description, '_')));
        $tail = trim(mb_substr(preg_replace('/\s+/u', ' ', (string) $tail), 0, 60), ' ._-');

        return sprintf('%02d_%s', $n, $date) . ($tail !== '' ? '_' . $tail : '');
    }
}
