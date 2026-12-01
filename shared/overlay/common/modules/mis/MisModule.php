<?php
// namespace common\modules\mis

declare(strict_types=1);

namespace common\modules\mis;

use common\modules\AppModule;

/** МИС: Импорт пациентов и сотрудников из МИС, API для МИС. Настройки — settings.php рядом. */
final class MisModule extends AppModule
{
    public function id(): string
    {
        return 'mis';
    }

    public function title(): string
    {
        return 'МИС';
    }

    public function description(): string
    {
        return 'Импорт пациентов и сотрудников из МИС, API для МИС';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function requires(): array
    {
        return ['patient'];
    }

    public function workers(): array
    {
        return ['mis-import'];
    }

    public function tables(): array
    {
        return ['mis_import_state', 'mis_user', 'patient_mis_card'];
    }
}
