<?php

declare(strict_types=1);

namespace frontend\components;

use Medportal\Core\Modules\ModuleRegistry;

/**
 * Кабинет сотрудника (spec/MODULES.md, раздел 5): страницы — обычные контроллеры frontend клиники (`/patient`, `/video`, `/pacs-study`…),
 * базовый — StaffController. Вход — право staff.cabinet, разделы и кнопки — права модулей из AppModule::actions() (интерфейс `medadmin`).
 */
final class Cabinet
{
    /** Право входа в кабинет сотрудника (все отделения). */
    public const ENTRY = 'staff.cabinet';

    /** Интерфейс в AppModule::actions() модулей: таблица «действие кабинета → право». */
    public const ACTIONS = 'medadmin';

    /**
     * Можно ли текущему сотруднику действие кабинета (`document/publish`, `study/archive-delete`…) — право модуля из AppModule::actions().
     * Для кнопок и ссылок во вьюхах: кнопка видна ровно тогда, когда действие пропустит StaffController.
     */
    public static function can(string $route): bool
    {
        return ModuleRegistry::canRoute(self::ACTIONS, $route);
    }
}
