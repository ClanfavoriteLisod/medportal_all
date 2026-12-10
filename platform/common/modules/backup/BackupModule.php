<?php
// namespace common\modules\backup

declare(strict_types=1);

namespace common\modules\backup;

use common\modules\AppModule;

/** Резервные копии базы и настроек (spec/BACKUP-UPDATE.md, раздел 2): backend → Система → Резервные копии. Настройки — settings.php рядом. */
final class BackupModule extends AppModule
{
    public function id(): string
    {
        return 'backup';
    }

    public function title(): string
    {
        return 'Резервные копии';
    }

    public function description(): string
    {
        return 'Копии базы и настроек: вручную и по расписанию, проверка, скачивание, восстановление';
    }

    public function canDisable(): bool
    {
        return false;
    }

    public function tables(): array
    {
        return ['backup_copy'];
    }
}
