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

    /** Документы из МИС в карточке пациента (вкладка «Документы»): список и просмотр — как документы, взять в карточку — как загрузка. */
    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'mis-doc/list' => 'document.view',
                'mis-doc/view' => 'document.view',
                'mis-doc/take' => 'document.upload',
            ],
        ]]);
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['mis_import_state', 'mis_user', 'patient_mis_card', 'branch', 'staff_branch_id', 'mis_doc_part', 'mis_doc_layout']]);
    }
}
