<?php

declare(strict_types=1);

namespace common\components\hold;

use common\components\pacs\PacsStudyFinder;
use Medportal\Core\Modules\ModuleRegistry;
use Yii;

/**
 * Входит ли исследование в группу «ждать разрешения» (spec/STUDY-HOLD.md, роль «Rule»): модальность из study_hold.modalities, исследование
 * сделано не раньше study_hold.since (дата начала работы правила) и, если список не пуст, среди отправителей в PACS («Кем добавлено», AE Title)
 * есть один из study_hold.source_aets. Модуль выключен или список
 * модальностей пуст — никого не задерживает. Отправителей узнать не удалось (PACS недоступен) — задерживает: лучше подождать, чем выдать без реконструкции.
 */
final class StudyHoldRule
{
    public static function enabled(): bool
    {
        return ModuleRegistry::isEnabled('study_hold') && self::modalities() !== [];
    }

    /** @param array<string,mixed> $st строка исследования PACS (mods_in_study, added_by или pk + server_id) */
    public static function matches(array $st): bool
    {
        if (!self::enabled()) {
            return false;
        }
        if (array_intersect(self::split((string) ($st['mods_in_study'] ?? $st['modality'] ?? '')), self::modalities()) === []) {
            return false;
        }
        if (!self::afterStart($st)) {
            return false; // сделано до начала работы правила — выдаём как обычно
        }
        $aets = self::list('study_hold.source_aets');
        if ($aets === []) {
            return true;
        }
        $added = self::addedBy($st);

        return $added === null || array_intersect($added, $aets) !== [];
    }

    /** Исследование сделано не раньше даты начала study_hold.since (пусто — все; даты исследования нет — считаем новым). */
    public static function afterStart(array $st): bool
    {
        $since = trim((string) Yii::$app->settings->get('study_hold.since'));
        $date = substr(trim((string) ($st['study_datetime'] ?? '')), 0, 10);
        if ($since === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return true;
        }

        return $date >= $since;
    }

    /** @return string[] */
    public static function modalities(): array
    {
        return self::list('study_hold.modalities');
    }

    /** @return string[]|null отправители исследования (AE Title, верхний регистр) или null — узнать не удалось */
    private static function addedBy(array $st): ?array
    {
        if (isset($st['added_by']) && is_array($st['added_by'])) {
            return array_map(static fn ($v): string => strtoupper(trim((string) $v)), $st['added_by']);
        }
        if (empty($st['pk']) || !isset($st['server_id'])) {
            return null;
        }
        try {
            $x = PacsStudyFinder::extras([$st])[$st['server_id'] . ':' . $st['pk']]['added_by'] ?? null;
        } catch (\Throwable $e) {
            Yii::warning('Выдача после разрешения: отправители исследования не получены: ' . $e->getMessage(), 'study_hold');

            return null;
        }

        return is_array($x) ? array_map(static fn ($v): string => strtoupper(trim((string) $v)), $x) : null;
    }

    /** @return string[] */
    private static function list(string $setting): array
    {
        return self::split((string) Yii::$app->settings->get($setting));
    }

    /** «CT, MR\SR» → [CT, MR, SR]. @return string[] */
    private static function split(string $v): array
    {
        return array_values(array_unique(array_filter(array_map(static fn ($x): string => strtoupper(trim($x)), preg_split('/[\\\\,;\s]+/', $v) ?: []), static fn ($x): bool => $x !== '')));
    }
}
