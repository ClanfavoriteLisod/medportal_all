<?php
// namespace common\modules\pacs

declare(strict_types=1);

namespace common\modules\pacs;

use common\modules\AppModule;

/** PACS: Серверы PACS (dcm4chee 2.x / 5.x), приёмники, скачивание и подготовка исследований. Настройки — settings.php рядом. */
final class PacsModule extends AppModule
{
    public function id(): string
    {
        return 'pacs';
    }

    public function title(): string
    {
        return 'PACS';
    }

    public function description(): string
    {
        return 'Серверы PACS (dcm4chee 2.x / 5.x), приёмники, скачивание и подготовка исследований';
    }

    public function kind(): string
    {
        return self::KIND_INTEGRATION;
    }

    public function permissions(): array
    {
        return self::bySide(['clinic' => [
            'pacs.search' => 'Исследования в PACS: поиск',
            'pacs.jobs' => 'Задания скачивания из PACS и их журналы (IT)',
        ]]);
    }

    public function actions(): array
    {
        return self::bySide(['clinic' => [
            'medadmin' => [
                'pacs-study/index' => 'pacs.search',
                'download/*' => 'pacs.jobs',
            ],
            'api' => [
                'pacs-studies/*' => 'pacs.search',
                'jobs/*' => 'pacs.jobs',
            ],
        ]]);
    }

    /** Разделы меню рабочего места (кабинета). */
    public function sections(): array
    {
        return self::bySide(['clinic' => ['workplace' => [
            'pacs' => [\Yii::t('medadmin', 'Исследования в PACS'), 'pacs-study/index', 20],
            'downloads' => [\Yii::t('medadmin', 'Скачивания'), 'download/index', 30],
        ]]]);
    }

    /** Вкладки карточки пациента в кабинете (экран medadmin.patient). */
    public function blocks(): array
    {
        return self::bySide(['clinic' => [
            'medadmin.patient' => [
                'downloads' => [\frontend\modules\medadmin\blocks\DownloadsBlock::class, 50],
            ],
        ]]);
    }

    public function workers(): array
    {
        return ['pacs-download', 'pacs-compress', 'pacs-prepare'];
    }

    /** Таблицы по приложениям (AppModule::bySide): '*' — общие, clinic, portal. */
    public function tables(): array
    {
        return self::bySide(['clinic' => ['pacs_server', 'pacs_receiver', 'pacs_download_job', 'pacs_study_size']]);
    }
}
