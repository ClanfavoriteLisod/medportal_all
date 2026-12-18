<?php

declare(strict_types=1);

namespace common\components\video;

use common\components\storage\RemovalOwnerInterface;
use common\models\VideoRecord;

/** Видео процедур (файл и обложка) на странице «Ошибки удаления» (пакет storage, точка storage.removal модуля video; spec/AUDIT-FIXES.md 4.1). */
final class VideoRemovalOwner implements RemovalOwnerInterface
{
    public const OWNER = 'video_record';

    public function label(): string
    {
        return 'Видео';
    }

    public function describe(array $ownerIds): array
    {
        $out = [];
        foreach (VideoRecord::find()->where(['id' => array_map('intval', $ownerIds)])->all() as $v) {
            $out[(string) $v->id] = $v->title . ' · пациент #' . (int) $v->patient_id . ' · ' . $v->status;
        }

        return $out;
    }

    /** Запись ещё указывает на этот файл — ссылка стирается (при удалении записи её ключи уже стёрты). */
    public function removed(string $ownerId, string $storageKey): void
    {
        VideoRecord::updateAll(['storage_key' => null], ['id' => (int) $ownerId, 'storage_key' => $storageKey]);
        VideoRecord::updateAll(['poster_key' => null], ['id' => (int) $ownerId, 'poster_key' => $storageKey]);
    }
}
