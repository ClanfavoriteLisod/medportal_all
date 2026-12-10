<?php
// namespace common\modules\menu

declare(strict_types=1);

namespace common\modules\menu;

use common\modules\AppModule;

/**
 * Меню: редактор бокового меню backend и frontend («Система → Меню»). Состав по умолчанию — в файлах (`<app>/config/menu.php`
 * основы + `app-menu.php` приложения), здесь — правки поверх: порядок, перенос между разделами, подписи, скрытие, права на показ,
 * свои разделы и ссылки (таблица `menu_config`, NavMenu). Модуль выключен — меню как в файлах.
 */
final class MenuModule extends AppModule
{
    public function id(): string
    {
        return 'menu';
    }

    public function title(): string
    {
        return 'Меню';
    }

    public function description(): string
    {
        return 'Редактор бокового меню backend и frontend: порядок, разделы, подписи, скрытие, права на показ, свои ссылки';
    }

    public function tables(): array
    {
        return ['menu_config'];
    }
}
