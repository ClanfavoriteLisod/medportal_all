<?php

declare(strict_types=1);

namespace common\components\archive;

use common\components\storage\RemovalOwnerInterface;
use common\models\HistoryWorkerArchive;
use common\models\StudyArchive;

/**
 * Архивы исследований на странице «Ошибки удаления» (пакет storage, точка storage.removal модуля study; spec/AUDIT-FIXES.md 4.1).
 * Запись архива обычно уже удалена (след — в истории архивов); ссылка на файл — сама строка ошибки удаления.
 */
final class ArchiveRemovalOwner implements RemovalOwnerInterface
{
    public const OWNER = 'study_archive';

    public function label(): string
    {
        return 'Архив исследования';
    }

    public function describe(array $ownerIds): array
    {
        $ids = array_map('intval', $ownerIds);
        $out = [];
        foreach (HistoryWorkerArchive::find()->where(['archive_id' => $ids])->all() as $h) {
            $out[(string) $h->archive_id] = $h->name . ' · пациент #' . (int) $h->patient_id . ' · удалён';
        }
        foreach (StudyArchive::find()->where(['id' => $ids])->all() as $a) {
            $out[(string) $a->id] = $a->name . ' · пациент #' . (int) $a->patient_id;
        }

        return $out;
    }

    /** Запись архива ещё есть и указывает на этот файл — ссылка стирается (у выгруженного заново — свой ключ). */
    public function removed(string $ownerId, string $storageKey): void
    {
        StudyArchive::updateAll(['storage_key' => null, 'storage_code' => null], ['id' => (int) $ownerId, 'storage_key' => $storageKey]);
    }
}
