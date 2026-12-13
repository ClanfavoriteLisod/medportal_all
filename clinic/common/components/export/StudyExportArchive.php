<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\files\Dirs;
use common\components\pacs\ArchivePacker;
use common\components\pacs\SevenZip;
use common\models\PacsServer;
use common\models\Patient;
use common\models\StudyExport;
use common\models\StudyExportItem;
use Yii;

/**
 * Архив выгрузки: папка на исследование (файлы подготовленных заданий — жёсткими ссылками), упаковка общим упаковщиком
 * (ArchivePacker::packAs, без пароля, формат — study_export.format). Куда отправить архив — не его дело.
 */
final class StudyExportArchive
{
    public readonly string $file;
    public readonly string $name;
    public readonly int $size;
    public readonly int $count;
    public readonly string $log;
    private readonly string $stage;

    private function __construct(StudyExport $e)
    {
        $fmt = (string) Yii::$app->settings->get('study_export.format') === '7z' ? '7z' : 'zip';
        $this->name = self::archiveName($e->patient, $fmt);
        $this->stage = rtrim(PacsServer::spoolDir(), '/') . '/export_' . $e->id; // рядом с папками заданий: ссылки вместо копирования
        $this->file = $this->stage . '.' . $fmt;
    }

    /** Собрать архив выгрузки. После отправки — cleanup(). */
    public static function build(StudyExport $e): self
    {
        $a = new self($e);
        $a->cleanup();
        $s = Yii::$app->settings;
        try {
            if (!@mkdir($a->stage, 0775, true) && !is_dir($a->stage)) {
                throw new \RuntimeException('Не удалось создать папку ' . $a->stage);
            }
            $items = $e->items;
            foreach ($items as $i => $it) {
                Dirs::linkTree((string) $it->job->dir, $a->stage . '/' . self::folderName($it, $i + 1));
            }
            $bin = SevenZip::binary((string) $s->get('archive.7z_path')) ?? throw new \RuntimeException('Не найден 7-Zip (7zz, 7z или 7za).');
            $packer = new ArchivePacker($bin, max(60, 60 * (int) $s->get('archive.timeout_min')));
            $log = $packer->packAs($a->stage, $a->file, pathinfo($a->file, PATHINFO_EXTENSION), 1);
        } finally {
            Dirs::remove($a->stage);
        }
        $a->count = count($items);
        $a->size = (int) filesize($a->file);
        $a->log = $log . sprintf("Архив %s: %d иссл., %.1f МБ.\n", $a->name, $a->count, $a->size / 1048576);

        return $a;
    }

    /** Убрать временные папку и файл архива. */
    public function cleanup(): void
    {
        Dirs::remove($this->stage);
        @unlink($this->file);
    }

    /** Убрать остатки выгрузки, если архив не дошёл до cleanup() (сбой посреди шага). */
    public static function cleanupFor(StudyExport $e): void
    {
        $stage = rtrim(PacsServer::spoolDir(), '/') . '/export_' . $e->id;
        Dirs::remove($stage);
        @unlink($stage . '.zip');
        @unlink($stage . '.7z');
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
