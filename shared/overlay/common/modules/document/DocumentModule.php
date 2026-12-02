<?php
// namespace common\modules\document

declare(strict_types=1);

namespace common\modules\document;

use common\modules\AppModule;

/** Документы: Документы пациента: загрузка, версии, публикация, прикрепление. Настройки — settings.php рядом. */
final class DocumentModule extends AppModule
{
    public function id(): string
    {
        return 'document';
    }

    public function title(): string
    {
        return 'Документы';
    }

    public function description(): string
    {
        return 'Документы пациента: загрузка, версии, публикация, прикрепление';
    }

    public function requires(): array
    {
        return ['patient', 'storage'];
    }

    public function tables(): array
    {
        return ['document', 'document_study', 'patient_document', 'patient_document_study', 'patient_document_version'];
    }

    /** Облачные копии документов: клиника — patient_document, портал — document. */
    public function storageRefs(): array
    {
        return [
            ['table' => '{{%patient_document}}', 'code' => 'storage_code', 'key' => 'storage_key', 'label' => 'документов', 'adopt' => true],
            ['table' => '{{%document}}', 'code' => 'storage_code', 'key' => 'storage_key', 'label' => 'документов', 'adopt' => true],
        ];
    }

    public function portal(): bool
    {
        return true;
    }
}
