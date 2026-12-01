<?php
// namespace common\modules\mail

declare(strict_types=1);

namespace common\modules\mail;

use common\modules\AppModule;

/** Почта: Отправка писем пациентам (SMTP). Настройки — settings.php рядом. */
final class MailModule extends AppModule
{
    public function id(): string
    {
        return 'mail';
    }

    public function title(): string
    {
        return 'Почта';
    }

    public function description(): string
    {
        return 'Отправка писем пациентам (SMTP)';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function tables(): array
    {
        return ['email_message'];
    }
}
