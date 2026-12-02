<?php

namespace console\controllers;

use common\components\pacs\ArchiveUploadService;
use common\components\storage\StorageRegistry;
use common\models\StudyArchive;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * Лишние архивы исследований в хранилище: объект лежит в patient/<ИД>/study/, а записи об архиве в базе нет (остались от прежних версий
 * или от сбоя при удалении). Пациент их не видит, но они занимают место.
 *
 *   php yii storage-orphans             # только показать, ничего не удаляя
 *   php yii storage-orphans --delete=1  # удалить найденное
 *
 * Объекты моложе часа не трогаются (возможно, идёт выгрузка). Объект считается нужным, если на него ссылается какой-либо архив в базе
 * (по ключу или по имени архива, у которого выгрузка ещё не завершена).
 */
class StorageOrphansController extends Controller
{
    /** @var int 1 — удалить найденное */
    public $delete = 0;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['delete']);
    }

    public function actionIndex(): int
    {
        $codes = [];
        foreach (StudyArchive::find()->select('storage_code')->distinct()->column() as $c) {
            $codes[(string) $c] = $c === null || $c === '' ? null : (string) $c;
        }
        $codes[''] = null; // хранилище архивов (записи без кода)
        $active = StorageRegistry::codeFor('study');
        $total = 0;
        $bytes = 0;
        foreach (array_unique(array_map(static fn ($c) => $c ?? $active, $codes)) as $code) {
            try {
                $storage = StorageRegistry::forCode($code);
                $objects = $storage->listKeys('patient/');
            } catch (\Throwable $e) {
                $this->stderr("Хранилище «{$code}»: пропущено — " . $e->getMessage() . "\n");
                continue;
            }
            $known = [];
            foreach (StudyArchive::find()->each(200) as $a) {
                /** @var StudyArchive $a */
                if ($a->storage_key !== null && $a->storage_key !== '') {
                    $known[(string) $a->storage_key] = true;
                }
                if ($a->patient_id !== null && $a->name !== null) {
                    $known[ArchiveUploadService::archiveKey($a)] = true; // выгрузка может быть в процессе: ключ ещё не записан
                }
            }
            $this->stdout("Хранилище «{$code}»: объектов patient/: " . count($objects) . "\n");
            foreach ($objects as $key => $mtime) {
                if (!str_contains($key, '/study/') || isset($known[$key]) || time() - $mtime < 3600) {
                    continue;
                }
                $size = 0;
                try {
                    $size = $storage->size($key);
                } catch (\Throwable $e) {
                }
                $this->stdout(sprintf("  %s  %s  %s\n", date('Y-m-d H:i', $mtime), str_pad(round($size / 1048576, 1) . ' МБ', 10, ' ', STR_PAD_LEFT), $key));
                $total++;
                $bytes += $size;
                if ((int) $this->delete === 1) {
                    try {
                        $storage->delete($key);
                    } catch (\Throwable $e) {
                        $this->stderr('    не удалён: ' . $e->getMessage() . "\n");
                    }
                }
            }
        }
        $this->stdout(($total === 0 ? 'Лишних архивов нет.' : sprintf('Лишних архивов: %d, %.1f МБ. %s', $total, $bytes / 1048576, (int) $this->delete === 1 ? 'Удалено.' : 'Чтобы удалить: php yii storage-orphans --delete=1')) . "\n");

        return ExitCode::OK;
    }
}
