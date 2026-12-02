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

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'patient.view' => 'Пациенты: список, поиск, карточка',
            'patient.history' => 'Карточка пациента: блок «История»',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'patient/index' => 'patient.view',
                'patient/suggest' => 'patient.view',
                'patient/recent' => 'patient.view',
                'patient/view' => 'patient.view',
                'patient/feed' => 'patient.history',
                'live/ticket' => 'patient.view',
            ],
            'api' => [
                'patients/*' => 'patient.view',
                'activity/events' => 'patient.history',
                'activity/patient' => 'patient.history',
                'notifications/index' => 'patient.history',
                'live/ticket' => 'patient.view',
            ],
        ]]);
    }

    /** Разделы меню рабочего места (кабинета). */
    public function sections(): array
    {
        return self::bySide(['clinic' => ['workplace' => [
            'patients' => [\Yii::t('medadmin', 'Пациенты'), 'patient/index', 10],
        ]]]);
    }

    /** Вкладки карточки пациента в кабинете (экран medadmin.patient). */
    public function blocks(): array
    {
        return self::bySide(['clinic' => [
            'medadmin.patient' => [
                'main' => [\frontend\modules\medadmin\blocks\MainBlock::class, 30],
                'activity' => [\frontend\modules\medadmin\blocks\ActivityBlock::class, 90],
            ],
        ]]);
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['*' => ['patient'], 'clinic' => ['patient_event', 'patient_recent', 'medadmin_personal', 'medadmin_assistant', 'medadmin_helper']]);
    }
}
