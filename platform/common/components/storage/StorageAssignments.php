<?php

declare(strict_types=1);

namespace common\components\storage;

use common\models\AuditLog;
use common\models\StorageAccess;
use common\models\StorageAssignment;
use common\models\StorageProfile;

/**
 * Правила назначений хранилищ (StoragePurposes): выбор хранилища и доступа, строки назначений-списков, «как у другого назначения» (same_as),
 * автодобавление в списки (follows), проверки. Сохраняет и сообщает приложению об изменении (StorageHooks::changed).
 */
final class StorageAssignments
{
    /** @return StorageAssignment[] строки назначения (для обычного — 0 или 1) */
    public static function rows(string $purpose): array
    {
        return StorageAssignment::find()->where(['purpose' => $purpose])->with(['profile', 'access'])->orderBy(['id' => SORT_ASC])->all();
    }

    /**
     * Задать хранилище обычного назначения (null — выключить) и доступ (только для for = other).
     *
     * @return string[] ошибки; пусто — сохранено
     */
    public static function set(string $purpose, ?int $profileId, ?int $accessId, bool $probe = true): array
    {
        $def = StoragePurposes::get($purpose);
        if ($def === null || $def['list']) {
            return ['Неизвестное назначение.'];
        }
        if ($def['same_as'] !== null) {
            $profileId = StorageRegistry::profileFor($def['same_as'])?->id;
            if ($profileId === null) {
                return ['Сначала задайте назначение «' . (StoragePurposes::get($def['same_as'])['label'] ?? $def['same_as']) . '».'];
            }
        }
        $current = self::rows($purpose)[0] ?? null;
        if ($profileId === null) {
            if ($current !== null) {
                $current->delete();
                self::audit($purpose, (string) $current->profile?->code, null);
                self::afterChange($purpose);
            }

            return [];
        }
        $profile = StorageProfile::findOne($profileId);
        if ($profile === null) {
            return ['Хранилище не найдено.'];
        }
        $access = $def['for'] === 'other' && $accessId !== null ? StorageAccess::findOne(['id' => $accessId, 'profile_id' => $profile->id]) : null;
        if ($def['for'] === 'other' && $accessId !== null && $access === null) {
            return ['Доступ не принадлежит выбранному хранилищу.'];
        }
        $errors = self::check($def, $profile, $access);
        if ($errors === [] && $probe) {
            $errors = self::probe($def, $profile, $access);
        }
        if ($errors !== []) {
            return $errors;
        }
        $old = $current?->profile?->code;
        $row = $current ?? new StorageAssignment(['purpose' => $purpose]);
        $row->profile_id = (int) $profile->id;
        $row->access_id = $access?->id;
        $row->save(false);
        self::audit($purpose, $old, (string) $profile->code);
        self::afterChange($purpose);

        return [];
    }

    /** Добавить хранилище в назначение-список (или сменить его доступ). @return string[] */
    public static function setListRow(string $purpose, int $profileId, ?int $accessId, bool $probe = true): array
    {
        $def = StoragePurposes::get($purpose);
        if ($def === null || !$def['list']) {
            return ['Неизвестное назначение.'];
        }
        $profile = StorageProfile::findOne($profileId);
        if ($profile === null) {
            return ['Хранилище не найдено.'];
        }
        $access = $accessId !== null ? StorageAccess::findOne(['id' => $accessId, 'profile_id' => $profile->id]) : null;
        if ($accessId !== null && $access === null) {
            return ['Доступ не принадлежит выбранному хранилищу.'];
        }
        $errors = self::check($def, $profile, $access);
        if ($errors === [] && $probe) {
            $errors = self::probe($def, $profile, $access);
        }
        if ($errors !== []) {
            return $errors;
        }
        $row = StorageAssignment::findOne(['purpose' => $purpose, 'profile_id' => $profile->id]) ?? new StorageAssignment(['purpose' => $purpose, 'profile_id' => $profile->id]);
        $isNew = $row->isNewRecord;
        $row->access_id = $access?->id;
        $row->save(false);
        if ($isNew) {
            self::audit($purpose, null, (string) $profile->code);
        }
        StorageHooks::current()->changed();

        return [];
    }

    /** Убрать хранилище из назначения-списка. Нельзя, пока в хранилище есть записи. @return string[] */
    public static function removeListRow(string $purpose, int $profileId): array
    {
        $row = StorageAssignment::findOne(['purpose' => $purpose, 'profile_id' => $profileId]);
        if ($row === null) {
            return [];
        }
        $code = (string) $row->profile?->code;
        if (StorageUsage::total($code) > 0) {
            return ['В хранилище «' . $row->profile?->name . '» есть записи: без него они станут недоступны. Убрать нельзя.'];
        }
        foreach (StoragePurposes::get($purpose)['follows'] ?? [] as $f) {
            if (StorageRegistry::codeFor($f) === $code) {
                return ['Хранилище выбрано в назначении «' . (StoragePurposes::get($f)['label'] ?? $f) . '»: сначала смените его там.'];
            }
        }
        $row->delete();
        self::audit($purpose, $code, null);
        StorageHooks::current()->changed();

        return [];
    }

    /**
     * Проверка без обращения к хранилищу: драйвер и режим доступа подходят назначению. @return string[]
     *
     * @param array $def описание назначения (StoragePurposes::get)
     */
    public static function check(array $def, StorageProfile $profile, ?StorageAccess $access): array
    {
        $driver = StorageProfileConfig::driver((string) $profile->driver);
        if ($driver === StorageProfileConfig::REMOTE_DRIVER) {
            return ['Хранилище «remote» получено от другого сервера: назначать его здесь нельзя.'];
        }
        if ($def['for'] === 'self') {
            $own = $profile->access;
            if ($driver === 'r2' && $own === null) {
                return ['У хранилища R2 нет основного доступа: добавьте его в «Доступы».'];
            }
            if ($own !== null && $driver !== 'local' && !$own->allows($def['mode'])) {
                return ['Основной доступ хранилища — «только чтение», а назначению нужна запись.'];
            }

            return [];
        }
        if ($driver === 'local') {
            return []; // ссылки на локальный диск — только на чтение; доступ — ключ подписи хранилища
        }
        if ($access === null) {
            return $driver === 'r2' ? ['Для R2 другой стороне нужен свой доступ (прав роли сервера у R2 нет).'] : [];
        }
        if (!$access->allows($def['mode'])) {
            return ['Доступ «' . $access->name . '» — только чтение, а назначению нужна запись.'];
        }

        return [];
    }

    /** Проверка подключения: своё назначение — основным доступом, чужое — выбранным (без доступа — не проверить). @return string[] */
    public static function probe(array $def, StorageProfile $profile, ?StorageAccess $access): array
    {
        if ($def['for'] === 'other' && ($access === null || StorageProfileConfig::driver((string) $profile->driver) === 'local')) {
            return [];
        }
        try {
            $s = StorageRegistry::build($profile, $def['for'] === 'self' ? null : $access);
            $r = $def['mode'] === 'write' ? StorageTester::run($s) : StorageTester::runRead($s);
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'lines' => [$e->getMessage()]];
        }

        return $r['ok'] ? [] : ['Проверка подключения не пройдена: ' . implode('; ', $r['lines'])];
    }

    /** После смены обычного назначения: «как у этого» (same_as) следуют за ним, списки (follows) получают хранилище. */
    private static function afterChange(string $purpose): void
    {
        $profile = StorageRegistry::profileFor($purpose);
        foreach (StoragePurposes::all() as $code => $def) {
            if ($def['same_as'] === $purpose) {
                $row = self::rows($code)[0] ?? null;
                if ($profile === null) {
                    $row?->delete();
                } elseif ($row !== null && (int) $row->profile_id !== (int) $profile->id) {
                    $row->profile_id = (int) $profile->id;
                    $row->access_id = null; // доступ был от прежнего хранилища — выбрать заново
                    $row->save(false);
                }
            }
            if ($profile !== null && $def['list'] && in_array($purpose, $def['follows'], true)
                && !StorageAssignment::find()->where(['purpose' => $code, 'profile_id' => $profile->id])->exists()) {
                (new StorageAssignment(['purpose' => $code, 'profile_id' => (int) $profile->id, 'access_id' => null]))->save(false);
                self::audit($code, null, (string) $profile->code);
            }
        }
        StorageRegistry::reset();
        StorageHooks::current()->changed();
    }

    /**
     * Почему нельзя удалить хранилище. @return string[]
     */
    public static function profileBlockers(StorageProfile $p): array
    {
        $out = [];
        $n = StorageUsage::total((string) $p->code);
        if ($n > 0) {
            $out[] = "В хранилище {$n} записей: без него они станут недоступны.";
        }
        foreach (StorageAssignment::find()->where(['profile_id' => $p->id])->all() as $a) {
            $out[] = 'Хранилище выбрано в назначении «' . (StoragePurposes::get($a->purpose)['label'] ?? $a->purpose) . '».';
        }

        return array_merge($out, StorageHooks::current()->deleteBlockers($p));
    }

    /** Почему нельзя удалить доступ. @return string[] */
    public static function accessBlockers(StorageAccess $a): array
    {
        $out = [];
        if ((int) $a->profile?->access_id === (int) $a->id) {
            $out[] = 'Это основной доступ хранилища: сначала сделайте основным другой.';
        }
        foreach (StorageAssignment::find()->where(['access_id' => $a->id])->all() as $row) {
            $out[] = 'Доступ выбран в назначении «' . (StoragePurposes::get($row->purpose)['label'] ?? $row->purpose) . '».';
        }

        return array_merge($out, StorageHooks::current()->deleteBlockers($a->profile, $a));
    }

    /** Предупреждения для страницы назначений: назначения без хранилища, чужие строки R2 без доступа и т. п. @return string[] */
    public static function warnings(): array
    {
        $out = [];
        foreach (StoragePurposes::all() as $code => $def) {
            $rows = self::rows($code);
            if (!$def['list'] && $rows === [] && StorageRegistry::hasProfiles()) {
                $out[] = '«' . $def['label'] . '»: хранилище не выбрано — новые файлы этого назначения не принимаются.';
            }
            foreach ($rows as $r) {
                if ($r->profile !== null && $def['for'] === 'other') {
                    foreach (self::check($def, $r->profile, $r->access) as $e) {
                        $out[] = '«' . $def['label'] . '», хранилище «' . $r->profile->name . '»: ' . $e;
                    }
                }
            }
        }

        return array_merge($out, StorageHooks::current()->warnings());
    }

    private static function audit(string $purpose, ?string $from, ?string $to): void
    {
        if (class_exists(AuditLog::class)) {
            AuditLog::log('storage_assignment', 0, AuditLog::ACTION_UPDATE, [$purpose => [$from, $to]]);
        }
    }
}
