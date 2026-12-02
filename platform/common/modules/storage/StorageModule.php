<?php
// namespace common\modules\storage

declare(strict_types=1);

namespace common\modules\storage;

use common\modules\AppModule;

/**
 * Хранилища файлов: хранилища (где лежат файлы), доступы (ключи), назначения (для чего какое хранилище; список назначений — common/config/storage-purposes.php
 * приложения). Backend → «Хранилища». Настройки — settings.php рядом (если приложение их задаёт).
 */
final class StorageModule extends AppModule
{
    public function id(): string
    {
        return 'storage';
    }

    public function title(): string
    {
        return 'Хранилища';
    }

    public function description(): string
    {
        return 'Хранилища файлов (S3, R2, локальный диск), ключи доступа и назначения';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function tables(): array
    {
        return ['storage_profile', 'storage_access', 'storage_assignment'];
    }
}
