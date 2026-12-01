<?php
// namespace common\modules\notify

declare(strict_types=1);

namespace common\modules\notify;

use common\modules\AppModule;

/** Уведомления пациентам: Отправка уведомлений пациентам по каналам SMS и почты. */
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
        return ['patient'];
    }

    public function workers(): array
    {
        return ['notification-sender'];
    }

    public function tables(): array
    {
        return ['notification'];
    }
}
