<?php

declare(strict_types=1);

namespace common\components\archive;

use common\models\StudyArchive;
use Yii;

/**
 * Срок хранения архива исследования в хранилище (spec/NAMING.md, роль «Retention»): конец срока, срок в днях по происхождению исследования,
 * истёк ли. Проход по срокам (продлить, скрыть, удалить) — воркер retention (RetentionService).
 */
final class ArchiveRetention
{
    /** Конец срока хранения копии: от выгрузки — now + дни; от первого скачивания — пока null (проставит выдача ссылки); 0 дней — бессрочно. */
    public static function expiresAt(int $now, int $days, string $retentionStart): ?int
    {
        if ($days <= 0 || $retentionStart !== 'upload') {
            return null;
        }

        return $now + $days * 86400;
    }

    /**
     * Срок хранения архива в днях с учётом происхождения исследования (основная клиника / принесено пациентом / филиал, О-5).
     * Происхождение запоминается в архиве при выгрузке; у старых записей оно «clinic» — общий срок.
     */
    public static function daysFor(StudyArchive $a): int
    {
        $s = Yii::$app->settings;

        return \common\components\retention\RetentionPolicy::archiveRetentionDays((string) $a->origin, [
            'storage_days' => (int) $s->get('storage.retention_days'),
            'external_mode' => (string) $s->get('storage.retention_external_mode'),
            'external_days' => (int) $s->get('storage.retention_external_days'),
            'branch_mode' => (string) $s->get('storage.retention_branch_mode'),
            'branch_days' => (int) $s->get('storage.retention_branch_days'),
        ]);
    }

    /** Срок хранения копии истёк (null — бессрочно или ещё не начался). */
    public static function isExpired(?int $expiresAt, int $now): bool
    {
        return $expiresAt !== null && $expiresAt <= $now;
    }
}
