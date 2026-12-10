<?php
// namespace common\modules\lists

declare(strict_types=1);

namespace common\modules\lists;

use common\modules\AppModule;

/**
 * Списки: именованные списки сотрудников, строк (с переводами) или объектов модулей; модули объявляют, какие списки им нужны
 * (AppModule::lists() — «слоты»), IT выбирает список в слоте — у рабочего места или общий на странице модуля.
 * «Система → Списки» — сами списки. В коде — common\components\lists\Lists.
 */
final class ListsModule extends AppModule
{
    public function id(): string
    {
        return 'lists';
    }

    public function title(): string
    {
        return 'Списки';
    }

    public function description(): string
    {
        return 'Списки сотрудников, строк и объектов для модулей: врачи, частые названия и т. п. — свой у рабочего места или общий';
    }

    public function tables(): array
    {
        return ['list_def', 'list_item', 'list_binding'];
    }
}
