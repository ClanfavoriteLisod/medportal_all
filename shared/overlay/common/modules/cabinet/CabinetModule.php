<?php
// namespace common\modules\cabinet

declare(strict_types=1);

namespace common\modules\cabinet;

use common\modules\AppModule;

/** Кабинет пациента: Кабинет пациента на портале: вход, согласия, ссылки «Поделиться». Настройки — settings.php рядом. */
final class CabinetModule extends AppModule
{
    public function id(): string
    {
        return 'cabinet';
    }

    public function title(): string
    {
        return 'Кабинет пациента';
    }

    public function description(): string
    {
        return 'Кабинет пациента на портале: вход, согласия, ссылки «Поделиться»';
    }

    public function requires(): array
    {
        return ['patient', 'portal'];
    }

    public function tables(): array
    {
        return ['patient_cabinet', 'patient_consent', 'patient_login_attempt'];
    }

    public function portal(): bool
    {
        return true;
    }
}
