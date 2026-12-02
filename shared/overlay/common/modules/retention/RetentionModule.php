<?php
// namespace common\modules\retention

declare(strict_types=1);

namespace common\modules\retention;

use common\modules\AppModule;

/** Сроки хранения: Сроки хранения архивов и документов в облаке, политика по истечении. Настройки — settings.php рядом. */
final class RetentionModule extends AppModule
{
    public function id(): string
    {
        return 'retention';
    }

    public function title(): string
    {
        return 'Сроки хранения';
    }

    public function description(): string
    {
        return 'Сроки хранения архивов и документов в облаке, политика по истечении';
    }

    public function requires(): array
    {
        return ['storage'];
    }

    public function workers(): array
    {
        return ['retention'];
    }

    public function tables(): array
    {
        return ['retention_request'];
    }
}
