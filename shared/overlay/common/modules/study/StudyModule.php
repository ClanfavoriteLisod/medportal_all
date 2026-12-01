<?php
// namespace common\modules\study

declare(strict_types=1);

namespace common\modules\study;

use common\modules\AppModule;

/** Исследования: Исследования пациента, подтверждение, архивы, выгрузка пациенту. Настройки — settings.php рядом. */
final class StudyModule extends AppModule
{
    public function id(): string
    {
        return 'study';
    }

    public function title(): string
    {
        return 'Исследования';
    }

    public function description(): string
    {
        return 'Исследования пациента, подтверждение, архивы, выгрузка пациенту';
    }

    public function requires(): array
    {
        return ['patient', 'pacs', 'storage'];
    }

    public function workers(): array
    {
        return ['archive-builder', 'archive-upload'];
    }

    public function tables(): array
    {
        return ['study', 'study_archive', 'study_event', 'study_share', 'patient_study_approval'];
    }

    public function portal(): bool
    {
        return true;
    }
}
