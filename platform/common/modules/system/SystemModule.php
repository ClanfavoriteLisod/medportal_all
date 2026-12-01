<?php
// namespace common\modules\system

declare(strict_types=1);

namespace common\modules\system;

use common\modules\AppModule;

/** Система: Название, вход и блокировка, состояние воркеров, подразделения, реестр модулей. Настройки — settings.php рядом. */
final class SystemModule extends AppModule
{
    public function id(): string
    {
        return 'system';
    }

    public function title(): string
    {
        return 'Система';
    }

    public function description(): string
    {
        return 'Название, вход и блокировка, состояние воркеров, подразделения, реестр модулей';
    }

    public function canDisable(): bool
    {
        return false;
    }

    public function workers(): array
    {
        return ['system-monitor', 'heartbeat'];
    }

    public function tables(): array
    {
        return ['setting', 'login_attempt', 'worker_state', 'history_worker_archive', 'branch', 'system_module', 'system_secret'];
    }
}
