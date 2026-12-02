<?php
// namespace common\modules\mail

declare(strict_types=1);

namespace common\modules\mail;

use common\modules\AppModule;

/** Почта: почтовые ящики (SMTP) — ящик по умолчанию = mailer приложения; другие модули выбирают свой ящик. Настройки — settings.php рядом. */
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
        return 'Почтовые ящики (SMTP): почта приложения; другие модули выбирают из них свой ящик';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function tables(): array
    {
        return ['mail_account'];
    }
}
