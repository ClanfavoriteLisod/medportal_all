<?php
// namespace common\modules\storage

declare(strict_types=1);

namespace common\modules\storage;

use common\modules\AppModule;

/** Хранилища: Профили облачных хранилищ R2/S3 и выдача файлов. Настройки — settings.php рядом. */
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
        return 'Профили облачных хранилищ R2/S3 и выдача файлов';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function tables(): array
    {
        return ['storage_profile'];
    }
}
