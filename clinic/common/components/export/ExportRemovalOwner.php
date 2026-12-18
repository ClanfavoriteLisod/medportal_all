<?php

declare(strict_types=1);

namespace common\components\export;

use common\components\storage\RemovalOwnerInterface;
use common\models\StudyExport;

/** Архивы выгрузок для рентгенолога на странице «Ошибки удаления» (пакет storage, точка storage.removal модуля study_export; spec/AUDIT-FIXES.md 4.1). */
final class ExportRemovalOwner implements RemovalOwnerInterface
{
    public const OWNER = 'study_export';

    public function label(): string
    {
        return 'Выгрузка для рентгенолога';
    }

    public function describe(array $ownerIds): array
    {
        $out = [];
        foreach (StudyExport::find()->where(['id' => array_map('intval', $ownerIds)])->all() as $e) {
            $out[(string) $e->id] = (string) $e->name . ' · пациент #' . (int) $e->patient_id . ' · ' . $e->status;
        }

        return $out;
    }

    /** Запись выгрузки уже помечена удалённой (removed_at) — стирать нечего. */
    public function removed(string $ownerId, string $storageKey): void
    {
    }
}
