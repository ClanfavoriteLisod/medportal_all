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

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['staff_contact', 'staff_notification', 'staff_notify_kind', 'staff_notify_pref']]);
    }
}
