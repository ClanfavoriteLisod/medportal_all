<?php
// namespace common\modules\staff

declare(strict_types=1);

namespace common\modules\staff;

use common\modules\AppModule;

/** Сотрудники: Контакты сотрудников и уведомления сотрудникам (мед.администраторам и IT). Настройки — settings.php рядом. */
final class StaffModule extends AppModule
{
    public function id(): string
    {
        return 'staff';
    }

    public function title(): string
    {
        return 'Сотрудники';
    }

    public function description(): string
    {
        return 'Контакты сотрудников и уведомления сотрудникам (мед.администраторам и IT)';
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'staff.inbox' => 'Свои уведомления (колокольчик)',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'inbox/*' => 'staff.inbox',
            ],
            'api' => [
                'inbox/*' => 'staff.inbox',
            ],
        ]]);
    }

    public function workers(): array
    {
        return ['staff-notifier'];
    }

    /** Личные мед.администраторы и помощники — списки модуля «Списки». */
    public function requires(): array
    {
        return ['lists'];
    }

    /** Списки модуля «Списки»: кто личный мед.администратор и кто помощник (раньше — отметки на странице «Личные мед.администраторы»). */
    public function lists(): array
    {
        return self::bySide(['clinic' => [
            'staff.personal_admins' => [
                'kind' => 'users', 'scope' => 'global', 'label' => 'Личные мед.администраторы',
                'help' => 'Попадают в список «Администратор» фильтра пациентов, к ним закрепляются помощники. Учитываются только участники групп мед.администраторов.',
            ],
            'staff.helpers' => [
                'kind' => 'users', 'scope' => 'global', 'label' => 'Помощники мед.администраторов',
                'help' => 'Видят пациентов своих администраторов в «Мои», получают их уведомления. Закрепление — на странице «Личные мед.администраторы».',
            ],
        ]]);
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['staff_contact', 'staff_notification', 'staff_notify_kind', 'staff_notify_pref']]);
    }
}
