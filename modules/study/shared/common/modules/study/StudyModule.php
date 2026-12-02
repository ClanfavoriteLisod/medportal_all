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

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'study.view' => 'Исследования: просмотр, скачать архив, буклет',
            'study.decide' => 'Исследования: решение (опубликовать / скрыть)',
            'study.notify' => 'Исследования: повторное уведомление, буклет на почту',
            'study.archive' => 'Архивы: перевыгрузить, пересобрать',
            'study.archive-delete' => 'Архивы: удалить (IT)',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'patient/study-block' => 'study.view',
                'study/archive-download' => 'study.view',
                'study/booklet' => 'study.view',
                'study/study-decision' => 'study.decide',
                'study/notify-resend' => 'study.notify',
                'study/booklet-email' => 'study.notify',
                'study/archive-reupload' => 'study.archive',
                'study/archive-rebuild' => 'study.archive',
                'study/archive-delete' => 'study.archive-delete',
            ],
            'api' => [
                'studies/index' => 'study.view',
                'studies/progress' => 'study.view',
                'studies/booklet' => 'study.view',
                'studies/decision' => 'study.decide',
                'studies/notify' => 'study.notify',
                'studies/booklet-email' => 'study.notify',
                'studies/reupload' => 'study.archive',
                'studies/rebuild' => 'study.archive',
                'studies/archive-delete' => 'study.archive-delete',
            ],
        ]]);
    }

    /** Вкладки карточки пациента в кабинете (экран medadmin.patient). */
    public function blocks(): array
    {
        return self::bySide(['clinic' => [
            'medadmin.patient' => [
                'studies' => [\frontend\modules\medadmin\blocks\StudiesBlock::class, 10],
            ],
        ]]);
    }

    public function workers(): array
    {
        return ['archive-builder', 'archive-upload'];
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['study_archive', 'patient_study_approval', 'history_worker_archive'], 'portal' => ['study', 'study_share']]);
    }

    /** Архивы исследований: клиника — study_archive, портал — study. */
    public function storageRefs(): array
    {
        return [
            ['table' => '{{%study_archive}}', 'code' => 'storage_code', 'key' => 'storage_key', 'label' => 'архивов', 'adopt' => true],
            ['table' => '{{%study}}', 'code' => 'archive_storage', 'key' => 'archive_key', 'label' => 'архивов', 'adopt' => true],
        ];
    }

    public function portal(): bool
    {
        return true;
    }
}
