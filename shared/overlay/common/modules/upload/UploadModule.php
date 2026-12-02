<?php
// namespace common\modules\upload

declare(strict_types=1);

namespace common\modules\upload;

use common\modules\AppModule;

/** Отправки от пациентов: Файлы, которые пациент присылает в клинику через портал, и их проверка. Настройки — settings.php рядом. */
final class UploadModule extends AppModule
{
    public function id(): string
    {
        return 'upload';
    }

    public function title(): string
    {
        return 'Отправки от пациентов';
    }

    public function description(): string
    {
        return 'Файлы, которые пациент присылает в клинику через портал, и их проверка';
    }

    public function requires(): array
    {
        return ['patient', 'storage', 'portal'];
    }

    public function workers(): array
    {
        return ['upload-intake'];
    }

    public function tables(): array
    {
        return ['patient_upload', 'patient_upload_study'];
    }

    public function portal(): bool
    {
        return true;
    }
}
