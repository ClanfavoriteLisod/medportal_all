<?php

declare(strict_types=1);

namespace common\components\storage;

use common\models\StorageProfile;
use Yii;

/**
 * Какое хранилище использовать. У каждой записи (архива, документа) в storage_code хранится код профиля, в который она выгружена:
 *   — код профиля → хранилище этого профиля (настраивается в backend → Хранилище);
 *   — пусто, «default» → прежнее хранилище из файла common/config/storage-local.php (компонент `storage`): так работают записи, созданные до появления профилей.
 * Новые выгрузки идут в активный профиль; профилей назначения ещё нет вовсе — в компонент `storage` (как раньше). Если профили есть, но все выключены, новые
 * выгрузки не идут никуда и завершаются ошибкой. Смена активного профиля и выключение прежние записи не затрагивают.
 */
final class StorageRegistry
{
    public const LEGACY = 'default';

    /** Начало сообщения об ошибке, когда хранилище выключено: по нему интерфейс узнаёт такую ошибку и скрывает подробности от не-IT. */
    public const OFF_PREFIX = 'Хранилище выключено';
    private const OFF_NO_ACTIVE = 'Хранилище выключено: активного профиля нет. Включите профиль в backend → Хранилище («Сделать активным»).';

    /** @var array<string,StorageInterface> */
    private static $cache = [];

    /** Код для записи новой выгрузки: код активного профиля или null (прежний компонент). */
    public static function activeCode(string $purpose = 'main'): ?string
    {
        $p = self::activeProfile($purpose);

        return $p === null ? null : (string) $p->code;
    }

    /** Активный профиль для назначения: main — архивы и документы, buffer — отправки пациентов. */
    public static function activeProfile(string $purpose = 'main'): ?StorageProfile
    {
        try {
            return StorageProfile::findOne(['is_active' => 1, 'purpose' => $purpose]);
        } catch (\Throwable $e) {
            return null; // таблицы ещё нет (до миграции): работаем по-старому
        }
    }

    /** Это сообщение «хранилище выключено»? */
    public static function isOffMessage(?string $message): bool
    {
        if ($message === null) {
            return false;
        }

        // в БД сообщение лежит кодом (Tr::store), у старых записей — русским текстом
        return str_starts_with($message, self::OFF_PREFIX) || $message === \common\components\i18n\Tr::codeOf(self::OFF_NO_ACTIVE);
    }

    /** Есть ли профили этого назначения (хоть один, включая неактивные). */
    public static function hasProfiles(string $purpose = 'main'): bool
    {
        try {
            return StorageProfile::find()->where(['purpose' => $purpose])->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Код для новой выгрузки. Профили есть, но активного нет (хранилище выключено) — ошибка, а не молчаливый переход в прежнее хранилище.
     *
     * @throws StorageException
     */
    public static function codeForUpload(string $purpose = 'main'): ?string
    {
        $code = self::activeCode($purpose);
        if ($code === null && self::hasProfiles($purpose)) {
            throw new StorageException(self::OFF_NO_ACTIVE);
        }

        return $code;
    }

    /** Хранилище для новой выгрузки. @throws StorageException */
    public static function active(): StorageInterface
    {
        return self::forCode(self::codeForUpload());
    }

    /**
     * Хранилище записи по её коду. @throws StorageException если профиля нет или хранилище не настроено
     */
    public static function forCode(?string $code): StorageInterface
    {
        $code = $code === null || $code === '' ? self::LEGACY : $code;
        if (isset(self::$cache[$code])) {
            return self::$cache[$code];
        }
        if ($code === self::LEGACY) {
            if (!Yii::$app->has('storage')) {
                throw new StorageException('Хранилище не настроено: создайте профиль в backend → Хранилище или задайте common/config/storage-local.php.');
            }

            return self::$cache[$code] = Yii::$app->get('storage');
        }
        $p = StorageProfile::findOne(['code' => $code]);
        if ($p === null) {
            throw new StorageException("Профиль хранилища «{$code}» не найден (удалён или не создан на этом сервере).");
        }
        try {
            /** @var StorageInterface $s */
            $s = Yii::createObject($p->componentConfig());
        } catch (\Throwable $e) {
            throw new StorageException("Профиль «{$code}»: " . $e->getMessage());
        }

        return self::$cache[$code] = $s;
    }

    /** Подпись хранилища записи для списков: название профиля или «прежнее (файл настроек)». */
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

        return $p !== null ? (string) $p->name : $code . ' (профиль удалён)';
    }

    /** Сброс кэша (после правки профиля в том же запросе). */
    public static function reset(): void
    {
        self::$cache = [];
    }
}
