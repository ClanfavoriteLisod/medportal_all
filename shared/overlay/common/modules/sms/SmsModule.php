<?php
// namespace common\modules\sms

declare(strict_types=1);

namespace common\modules\sms;

use common\modules\AppModule;

/** SMS: SMS-шлюз: отправитель, формат номера. Настройки — settings.php рядом. */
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
        return 'SMS-шлюз: отправитель, формат номера';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function tables(): array
    {
        return ['sms_message'];
    }
}
