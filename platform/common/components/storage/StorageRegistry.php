<?php

declare(strict_types=1);

namespace common\components\storage;

use common\models\StorageAccess;
use common\models\StorageAssignment;
use common\models\StorageProfile;
use Yii;

/**
 * Какое хранилище использовать. У каждой записи (архива, документа …) в storage_code хранится код хранилища, в которое она выгружена:
 *   — код хранилища → это хранилище с его основным доступом (backend → Хранилища);
 *   — пусто, «default» → прежнее хранилище из файла common/config/storage-local.php (компонент `storage`): записи, созданные до хранилищ в backend.
 * Новые выгрузки идут в хранилище назначения (StoragePurposes, backend → Хранилища → «Назначения»). Хранилищ в backend нет вовсе — в компонент
 * `storage` (как раньше). Хранилища есть, а назначение не задано — новые выгрузки не идут никуда и завершаются ошибкой «Хранилище выключено…».
 * Смена назначения прежние записи не затрагивает.
 */
final class StorageRegistry
{
    public const LEGACY = 'default';

    /** Начало сообщения об ошибке, когда хранилище выключено: по нему интерфейс узнаёт такую ошибку и скрывает подробности от не-IT. */
    public const OFF_PREFIX = 'Хранилище выключено';
    public const OFF_NOT_ASSIGNED = 'Хранилище выключено: для этого назначения хранилище не выбрано (backend → Хранилища → Назначения).';

    /** @var array<string,StorageInterface> */
    private static $cache = [];

    /** Хранилище назначения (для обычного назначения — единственное) или null. */
    public static function profileFor(string $purpose): ?StorageProfile
    {
        $p = StoragePurposes::get($purpose);
        if ($p !== null && $p['same_as'] !== null) {
            return self::profileFor($p['same_as']);
        }
        try {
            $a = StorageAssignment::find()->where(['purpose' => $purpose])->orderBy(['id' => SORT_ASC])->one();
        } catch (\Throwable $e) {
            return null; // таблицы ещё нет (до миграции)
        }

        return $a?->profile;
    }

    /** Код хранилища назначения или null. */
    public static function codeFor(string $purpose): ?string
    {
        $p = self::profileFor($purpose);

        return $p === null ? null : (string) $p->code;
    }

    /** Есть ли хранилища в backend (хоть одно). */
    public static function hasProfiles(): bool
    {
        try {
            return StorageProfile::find()->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Код для новой выгрузки по назначению; null — прежнее хранилище из файла (хранилищ в backend нет вовсе).
     * Хранилища есть, а назначение не задано — ошибка, а не молчаливый переход в прежнее хранилище.
     *
     * @throws StorageException
     */
    public static function codeForUpload(string $purpose): ?string
    {
        $code = self::codeFor($purpose);
        if ($code === null && self::hasProfiles()) {
            throw new StorageException(self::OFF_NOT_ASSIGNED);
        }

        return $code;
    }

    /** Хранилище для новой выгрузки по назначению. @throws StorageException */
    public static function for(string $purpose): StorageInterface
    {
        return self::forCode(self::codeForUpload($purpose));
    }

    /** Это сообщение «хранилище выключено»? (Приложение может хранить его кодом — тогда сверяет сам.) */
    public static function isOffMessage(?string $message): bool
    {
        return $message !== null && str_starts_with($message, self::OFF_PREFIX);
    }

    /**
     * Хранилище записи по её коду (основной доступ хранилища). @throws StorageException если хранилища нет или оно не настроено
     */
    public static function forCode(?string $code): StorageInterface
    {
        $code = $code === null || $code === '' ? self::LEGACY : $code;
        if (isset(self::$cache[$code])) {
            return self::$cache[$code];
        }
        if ($code === self::LEGACY) {
            if (!Yii::$app->has('storage')) {
                throw new StorageException('Хранилище не настроено: создайте хранилище в backend → Хранилища или задайте common/config/storage-local.php.');
            }

            return self::$cache[$code] = Yii::$app->get('storage');
        }
        $p = StorageProfile::findOne(['code' => $code]);
        if ($p === null) {
            throw new StorageException("Хранилище «{$code}» не найдено (удалено или не создано на этом сервере).");
        }

        return self::$cache[$code] = self::build($p, null);
    }

    /**
     * Хранилище с указанным доступом (проверка доступа, выдача ссылок другой стороне). null — основной доступ. Не кэшируется.
     *
     * @throws StorageException
     */
    public static function build(StorageProfile $p, ?StorageAccess $access): StorageInterface
    {
        try {
            /** @var StorageInterface $s */
            $s = Yii::createObject($p->componentConfig($access));
        } catch (\Throwable $e) {
            throw new StorageException("Хранилище «{$p->code}»: " . $e->getMessage());
        }

        return $s;
    }

    /** Подпись хранилища записи для списков: название или «прежнее (файл настроек)». */
    public static function label(?string $code): string
    {
        if ($code === null || $code === '' || $code === self::LEGACY) {
            return 'прежнее (storage-local.php)';
        }
        try {
            $p = StorageProfile::findOne(['code' => $code]);
        } catch (\Throwable $e) {
            $p = null;
        }

        return $p !== null ? (string) $p->name : $code . ' (хранилище удалено)';
    }

    /**
     * Хранилища, в которые пишет само приложение (назначения for = self), с подписями назначений — для проверок состояния.
     *
     * @return array<string,array{profile:StorageProfile,purposes:string[]}> код => хранилище и подписи назначений
     */
    public static function inUse(): array
    {
        $out = [];
        foreach (StoragePurposes::own() as $purpose) {
            $p = self::profileFor($purpose);
            if ($p !== null) {
                $out[(string) $p->code] ??= ['profile' => $p, 'purposes' => []];
                $out[(string) $p->code]['purposes'][] = StoragePurposes::get($purpose)['label'];
            }
        }

        return $out;
    }

    /** Сброс кэша (после правки хранилища в том же запросе). */
    public static function reset(): void
    {
        self::$cache = [];
    }
}
