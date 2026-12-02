<?php
// namespace common\modules\sms

declare(strict_types=1);

namespace common\modules\sms;

use common\modules\AppModule;

/** SMS: email-шлюз SMS-брокера; письма уходят через выбранный ящик модуля «Почта». Настройки — settings.php рядом. */
final class SmsModule extends AppModule
{
    public function id(): string
    {
        return 'sms';
    }

    public function title(): string
    {
        return 'SMS';
    }

    public function description(): string
    {
        return 'SMS через email-шлюз брокера: ящик модуля «Почта», домен шлюза, формат номера';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function requires(): array
    {
        return ['mail'];
    }

    public function tables(): array
    {
        return ['sms_message'];
    }
}
