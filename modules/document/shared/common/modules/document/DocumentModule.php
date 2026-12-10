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

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'document.view' => 'Документы: просмотр и скачивание',
            'document.upload' => 'Документы: загрузить, заменить, перевыгрузить',
            'document.publish' => 'Документы: опубликовать, скрыть, уведомить',
            'document.attach' => 'Документы: прикрепить к исследованию, открепить',
            'document.delete' => 'Документы: удалить',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'document/file' => 'document.view',
                'document/source-history' => 'document.view',
                'document/upload' => 'document.upload',
                'document/replace' => 'document.upload',
                'document/reupload' => 'document.upload',
                'document/publish' => 'document.publish',
                'document/hide' => 'document.publish',
                'document/attach' => 'document.attach',
                'document/detach' => 'document.attach',
                'document/delete' => 'document.delete',
            ],
            'api' => [
                'documents/index' => 'document.view',
                'documents/file' => 'document.view',
                'documents/create' => 'document.upload',
                'documents/replace' => 'document.upload',
                'documents/reupload' => 'document.upload',
                'documents/publish' => 'document.publish',
                'documents/hide' => 'document.publish',
                'documents/notify' => 'document.publish',
                'documents/attach' => 'document.attach',
                'documents/detach' => 'document.attach',
                'documents/remove' => 'document.delete',
            ],
        ]]);
    }

    /** Вкладки карточки пациента в кабинете (экран medadmin.patient). */
    public function blocks(): array
    {
        return self::bySide(['clinic' => [
            'medadmin.patient' => [
                'docs' => [\frontend\modules\medadmin\blocks\DocsBlock::class, 20],
            ],
        ]]);
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function lists(): array
    {
        return self::bySide(['clinic' => [
            'document.types' => [
                'kind' => 'values', 'scope' => 'global', 'label' => 'Типы документов',
                'help' => 'Что можно выбрать в поле «Тип» при загрузке документа; подпись уходит на портал вместе с документом. Код у существующего типа не меняйте.',
            ],
        ]]);
    }

    public function tables(): array
    {
        return self::bySide(['clinic' => ['patient_document', 'patient_document_study', 'patient_document_version'], 'portal' => ['document', 'document_study']]);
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
