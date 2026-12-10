<?php
// namespace common\modules\update

declare(strict_types=1);

namespace common\modules\update;

use common\modules\AppModule;

/** Обновление из backend (spec/BACKUP-UPDATE.md, раздел 3): версии из релизов CI, проверка, установка с копией перед ней, откат. */
final class UpdateModule extends AppModule
{
    public function id(): string
    {
        return 'update';
    }

    public function title(): string
    {
        return 'Обновление';
    }

    public function description(): string
    {
        return 'Установка версий из релизов (GitHub / Gitea) из backend: проверка, копия перед установкой, откат';
    }

    public function canDisable(): bool
    {
        return false;
    }

    public function requires(): array
    {
        return ['backup'];
    }
}
