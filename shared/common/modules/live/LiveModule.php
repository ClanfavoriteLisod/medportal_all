<?php
// namespace common\modules\live

declare(strict_types=1);

namespace common\modules\live;

use common\modules\AppModule;

/** Живые обновления: Мгновенное обновление страниц сотрудников без опроса (WebSocket). Настройки — settings.php рядом. */
final class LiveModule extends AppModule
{
    public function id(): string
    {
        return 'live';
    }

    public function title(): string
    {
        return 'Живые обновления';
    }

    public function description(): string
    {
        return 'Мгновенное обновление страниц сотрудников без опроса (WebSocket)';
    }

    public function workers(): array
    {
        return ['live-hub'];
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['live_ticket']]);
    }
}
