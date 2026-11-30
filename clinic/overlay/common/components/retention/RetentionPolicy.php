<?php

declare(strict_types=1);

namespace common\components\retention;

use Yii;

/**
 * Политика срока хранения (Син-12, Н-8): чистая логика без базы и хранилища — что делать с архивом или документом в данный момент.
 *
 * Варианты (настройки storage.expiry_policy, document.expiry_policy):
 *   1 — удалить из хранилища;   2 — скрыть от пациента и позже удалить;   3 — продлить, если пациент не скачивал (иначе удалить);
 *   4 — удалить, а пациенту дать «Підготувати образ» (для документов не применяется — как 1);
 *   5 — только для документов: удалить с облака и с сервера клиники (оригинал тоже, без восстановления).
 */
final class RetentionPolicy
{
    public const NONE = 'none';
    public const DELETE = 'delete';
    public const HIDE = 'hide';
    public const EXTEND = 'extend';
    /** Скрытое пролежало положенное время — удалить из хранилища. */
    public const PURGE_HIDDEN = 'purge_hidden';

    public const STATE_HIDDEN = 'hidden';
    public const STATE_DELETED = 'deleted';
    /** Закреплено администратором: бессрочно, политика не применяется (и первое скачивание срок не запускает). */
    public const STATE_PINNED = 'pinned';

    /**
     * @param array{expires_at:?int,retention_state:?string,retention_at:?int,extended_count:int,open_count:int} $item
     * @param array{policy:string,hide_days:int,extend_days:int,extend_max:int,lead:int} $cfg lead — за сколько секунд до срока уже можно продлевать (чтобы продление дошло до портала раньше срока)
     * @return array{action:string,expires_at:?int,rebuild:bool,purge:bool} purge — вместе с оригиналом на сервере клиники (политика 5, только документы)
     */
    public static function decide(array $item, int $now, array $cfg): array
    {
        $none = ['action' => self::NONE, 'expires_at' => null, 'rebuild' => false, 'purge' => false];
        $state = $item['retention_state'] ?? null;
        if ($state === self::STATE_DELETED || $state === self::STATE_PINNED) {
            return $none;
        }
        if ($state === self::STATE_HIDDEN) {
            $at = (int) ($item['retention_at'] ?? 0);

            return $at > 0 && $at + $cfg['hide_days'] * 86400 <= $now ? ['action' => self::PURGE_HIDDEN, 'expires_at' => null, 'rebuild' => false, 'purge' => false] : $none;
        }
        $exp = $item['expires_at'] ?? null;
        if ($exp === null) {
            return $none; // бессрочно, либо срок ещё не начался (отсчёт от первого скачивания)
        }
        $policy = $cfg['policy'];
        if ($policy === '3') {
            if ((int) $item['open_count'] === 0 && (int) $item['extended_count'] < $cfg['extend_max'] && $exp <= $now + $cfg['lead']) {
                return ['action' => self::EXTEND, 'expires_at' => self::extended($exp, $now, $cfg['extend_days']), 'rebuild' => false, 'purge' => false];
            }

            return $exp <= $now ? ['action' => self::DELETE, 'expires_at' => null, 'rebuild' => false, 'purge' => false] : $none;
        }
        if ($exp > $now) {
            return $none;
        }
        if ($policy === '2') {
            return ['action' => self::HIDE, 'expires_at' => null, 'rebuild' => false, 'purge' => false];
        }

        return ['action' => self::DELETE, 'expires_at' => null, 'rebuild' => $policy === '4', 'purge' => $policy === '5'];
    }

    /**
     * Срок хранения облачной копии документа, дней (0 — бессрочно). У документов, присланных пациентом (source = patient), может быть свой срок
     * (настройки upload.doc_retention*): «same» — как у остальных, «days» — свой, «unlimited» — бессрочно.
     *
     * @param array{storage_days:int,mode:string,days:int} $cfg
     */
    public static function documentRetentionDays(string $source, array $cfg): int
    {
        if ($source !== 'patient' || $cfg['mode'] === 'same') {
            return max(0, $cfg['storage_days']);
        }

        return $cfg['mode'] === 'unlimited' ? 0 : max(1, $cfg['days']);
    }

    /**
     * Срок хранения архива исследования, дней (0 — бессрочно): общий (storage.retention_days) либо свой для исследований, принесённых пациентом,
     * и для исследований филиалов (storage.retention_external_*, storage.retention_branch_*; режим «same» — общий, «days» — свой, «unlimited» — бессрочно).
     * У подразделения может быть собственный срок ($branchDays: NULL — по настройке филиалов, 0 — бессрочно).
     *
     * @param array{storage_days:int,external_mode:string,external_days:int,branch_mode:string,branch_days:int} $cfg
     */
    public static function archiveRetentionDays(string $origin, ?int $branchDays, array $cfg): int
    {
        $common = max(0, $cfg['storage_days']);
        if ($origin === StudyOrigin::PATIENT) {
            return self::byMode($cfg['external_mode'], $cfg['external_days'], $common);
        }
        if ($origin === StudyOrigin::BRANCH) {
            return $branchDays !== null ? max(0, $branchDays) : self::byMode($cfg['branch_mode'], $cfg['branch_days'], $common);
        }

        return $common;
    }

    private static function byMode(string $mode, int $days, int $common): int
    {
        if ($mode === 'unlimited') {
            return 0;
        }

        return $mode === 'days' ? max(1, $days) : $common;
    }

    /** Политика по истечении срока для документа: у присланных пациентом может быть своя («same» — общая документная). */
    public static function documentPolicy(string $source, string $documentPolicy, string $uploadPolicy): string
    {
        return $source === 'patient' && $uploadPolicy !== 'same' ? $uploadPolicy : $documentPolicy;
    }

    /** Новый срок при продлении: от текущего срока, а если он уже прошёл — от сейчас. */
    public static function extended(?int $current, int $now, int $days): int
    {
        return max($current ?? 0, $now) + max(1, $days) * 86400;
    }

    /**
     * Подпись состояния для мед.администратора.
     *
     * @param array{expires_at:?int,retention_state:?string,retention_at:?int} $item
     */
    public static function label(array $item, int $now, int $hideDays): string
    {
        $state = $item['retention_state'] ?? null;
        if ($state === self::STATE_DELETED) {
            return Yii::t('medadmin', 'удалено из хранилища по сроку{date}', ['date' => ($item['retention_at'] ?? null) ? ' (' . date('d.m.Y', (int) $item['retention_at']) . ')' : '']);
        }
        if ($state === self::STATE_PINNED) {
            return Yii::t('medadmin', 'бессрочно (закреплено администратором)');
        }
        if ($state === self::STATE_HIDDEN) {
            $until = (int) ($item['retention_at'] ?? 0) + $hideDays * 86400;

            return Yii::t('medadmin', 'скрыто от пациента, будет удалено {date}', ['date' => date('d.m.Y', $until)]);
        }
        $exp = $item['expires_at'] ?? null;
        if ($exp === null) {
            return Yii::t('medadmin', 'бессрочно или срок ещё не начался');
        }

        return $exp <= $now ? Yii::t('medadmin', 'срок истёк {date}', ['date' => date('d.m.Y', $exp)]) : Yii::t('medadmin', 'хранится до {date} ({days} дн.)', ['date' => date('d.m.Y', $exp), 'days' => max(0, (int) ceil(($exp - $now) / 86400))]);
    }
}
