<?php
// namespace common\modules\notify

declare(strict_types=1);

namespace common\modules\notify;

use common\modules\AppModule;

/** Уведомления пациентам: отправка по каналам SMS и почты; ящик для писем — notify.mail_account. Настройки — settings.php рядом. */
final class NotifyModule extends AppModule
{
    public function id(): string
    {
        return 'notify';
    }

    public function title(): string
    {
        return 'Уведомления пациентам';
    }

    public function description(): string
    {
        return 'Отправка уведомлений пациентам по каналам SMS и почты';
    }

    public function requires(): array
    {
        return ['patient', 'mail'];
    }

    /** Вкладки карточки пациента в кабинете (экран medadmin.patient). */
    public function blocks(): array
    {
        return self::bySide(['clinic' => [
            'medadmin.patient' => [
                'notifications' => [\frontend\modules\medadmin\blocks\NotificationsBlock::class, 80],
            ],
        ]]);
    }

    public function workers(): array
    {
        return ['notification-sender'];
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['notification']]);
    }
}
