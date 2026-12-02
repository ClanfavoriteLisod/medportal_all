<?php
// namespace common\modules\portal

declare(strict_types=1);

namespace common\modules\portal;

use common\modules\AppModule;

/** Портал пациента: Связь с порталом пациента: передача данных, события, команды. Настройки — settings.php рядом. */
final class PortalModule extends AppModule
{
    public function id(): string
    {
        return 'portal';
    }

    public function title(): string
    {
        return 'Портал пациента';
    }

    public function description(): string
    {
        return 'Связь с порталом пациента: передача данных, события, команды';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function workers(): array
    {
        return ['portal-sender', 'portal-fetch'];
    }

    public function tables(): array
    {
        return ['portal_server', 'portal_event', 'portal_command', 'portal_activity', 'portal_share'];
    }
}
