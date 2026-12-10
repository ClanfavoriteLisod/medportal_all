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

    /** Метка инструкции для пациента `[[upload]]` (клиника и портал). */
    public function extensions(): array
    {
        return self::bySide(['*' => ['guide.condition' => ['upload' => \common\components\upload\UploadGuideCondition::class]]]);
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'upload.view' => 'От пациентов: список, просмотр, скачать',
            'upload.decide' => 'От пациентов: принять, отклонить, вернуть, готово',
            'upload.delete' => 'От пациентов: удалить отправку',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'upload/index' => 'upload.view',
                'upload/view' => 'upload.view',
                'upload/download' => 'upload.view',
                'upload/accept' => 'upload.decide',
                'upload/reject' => 'upload.decide',
                'upload/restore' => 'upload.decide',
                'upload/done' => 'upload.decide',
                'upload/delete' => 'upload.delete',
            ],
            'api' => [
                'uploads/index' => 'upload.view',
                'uploads/view' => 'upload.view',
                'uploads/file' => 'upload.view',
                'uploads/accept' => 'upload.decide',
                'uploads/reject' => 'upload.decide',
                'uploads/restore' => 'upload.decide',
                'uploads/done' => 'upload.decide',
                'uploads/remove' => 'upload.delete',
            ],
        ]]);
    }

    /** Разделы меню рабочего места (кабинета). */
    public function sections(): array
    {
        return self::bySide(['clinic' => ['workplace' => [
            'uploads' => [\Yii::t('medadmin', 'От пациентов'), 'upload/index', 40],
        ]]]);
    }

    /** Вкладки карточки пациента в кабинете (экран medadmin.patient). */
    public function blocks(): array
    {
        return self::bySide(['clinic' => [
            'medadmin.patient' => [
                'uploads' => [\frontend\modules\medadmin\blocks\UploadsBlock::class, 60],
            ],
        ]]);
    }

    public function workers(): array
    {
        return ['upload-intake'];
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['*' => ['patient_upload'], 'clinic' => ['patient_upload_study']]);
    }

    public function portal(): bool
    {
        return true;
    }
}
