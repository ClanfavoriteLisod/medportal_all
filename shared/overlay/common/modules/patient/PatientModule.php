<?php
// namespace common\modules\patient

declare(strict_types=1);

namespace common\modules\patient;

use common\modules\AppModule;

/** Пациенты: Пациенты, поиск, карточка, история, ответственные сотрудники. Настройки — settings.php рядом. */
final class PatientModule extends AppModule
{
    public function id(): string
    {
        return 'patient';
    }

    public function title(): string
    {
        return 'Пациенты';
    }

    public function description(): string
    {
        return 'Пациенты, поиск, карточка, история, ответственные сотрудники';
    }

    public function tables(): array
    {
        return ['patient', 'patient_event', 'patient_recent', 'medadmin_personal', 'medadmin_assistant', 'medadmin_helper'];
    }
}
