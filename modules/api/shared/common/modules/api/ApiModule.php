<?php
// namespace common\modules\api

declare(strict_types=1);

namespace common\modules\api;

use common\modules\AppModule;

/** API: API v1 для программ и будущих интерфейсов, вход по токену и через домен. Настройки — settings.php рядом. */
final class ApiModule extends AppModule
{
    public function id(): string
    {
        return 'api';
    }

    public function title(): string
    {
        return 'API';
    }

    public function description(): string
    {
        return 'API v1 для программ и будущих интерфейсов, вход по токену и через домен';
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['api_token', 'api_sso_code'], 'portal' => ['api_nonce', 'api_command']]);
    }
}
