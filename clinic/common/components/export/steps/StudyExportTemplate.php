<?php

declare(strict_types=1);

namespace common\components\export\steps;

use Medportal\Tasks;
use common\components\pacs\RecompressFormat;
use common\models\StudyExport;
use Yii;

/**
 * Шаблон задачи «Выгрузка исследований для рентгенолога» (spec/TASKS.md, раздел 4, задача #2): у каждого исследования свои шаги
 * (скачивание, сжатие, DICOMDIR и просмотрщик — если включены), дальше общие: архив без пароля, FTP в DMZ, письмо получателю.
 * Результат — выгрузка (study_export): ссылка, срок на сервере, письмо; сроки хранения работают с ней, не с задачей.
 */
final class StudyExportTemplate implements Tasks\Template
{
    public const KIND = 'study_export';

    public function title(): string
    {
        return 'Выгрузка исследований для рентгенолога';
    }

    public function description(): string
    {
        return 'Выгрузка для описания: исследования пациента из PACS одним архивом на FTP в DMZ, ссылка — письмом получателю. Настройки — Модули → Выгрузка для описания.';
    }

    public function params(): array
    {
        $s = Yii::$app->settings;

        return [
            'recompress' => (string) $s->get('study_export.recompress'),
            'dicomdir' => (bool) $s->get('study_export.dicomdir'),
            'viewer' => (bool) $s->get('study_export.viewer'),
            'format' => (string) $s->get('study_export.format') === '7z' ? '7z' : 'zip',
            'days' => max(1, (int) $s->get('study_export.days')),
        ];
    }

    public function steps(array $params): array
    {
        return [
            ['kind' => 'pacs.download', 'per' => 'item'],
            ['kind' => 'dicom.compress', 'per' => 'item', 'enabled' => RecompressFormat::codec((string) ($params['recompress'] ?? '')) !== null, 'why' => '«Сжимать снимки» — нет'],
            ['kind' => 'dicom.dicomdir', 'per' => 'item', 'enabled' => (bool) ($params['dicomdir'] ?? false), 'why' => '«Класть DICOMDIR» выключено'],
            ['kind' => 'dicom.viewer', 'per' => 'item', 'enabled' => (bool) ($params['viewer'] ?? false), 'why' => '«Класть браузерный просмотрщик» выключено'],
            ['kind' => 'export.docs', 'per' => 'task', 'enabled' => (int) ($params['docs'] ?? 0) > 0, 'why' => 'документов для врача нет'],
            ['kind' => 'export.pack', 'per' => 'task'],
            ['kind' => 'export.ftp', 'per' => 'task'],
            ['kind' => 'export.mail', 'per' => 'task'],
        ];
    }

    public function statusChanged(Tasks\Models\Task $task): void
    {
        $e = ExportStepSupport::exportOf($task);
        if ($e === null) {
            return;
        }
        $onServer = $e->name !== null && $e->removed_at === null;
        switch ($task->status) {
            case Tasks\Models\Task::ACTIVE: // «Повторить»
                if ($e->status === StudyExport::ERROR) {
                    $e->updateAttributes(['status' => $onServer ? StudyExport::SENT : StudyExport::QUEUED, 'error' => null]);
                }
                if ($e->mail_status === 'failed') {
                    $e->updateAttributes(['mail_status' => null, 'mail_error' => null]);
                }
                break;
            case Tasks\Models\Task::ERROR:
                if ($onServer) { // архив на сервере, не ушло письмо
                    $e->updateAttributes(['mail_status' => 'failed', 'mail_error' => mb_strimwidth((string) $task->error, 0, 500, '…')]);
                } else {
                    $e->updateAttributes(['status' => StudyExport::ERROR, 'error' => mb_strimwidth((string) $task->error, 0, 1000, '…')]);
                }
                break;
            case Tasks\Models\Task::CANCELLED:
                if ($e->busy()) {
                    $e->updateAttributes(['status' => StudyExport::CANCELLED, 'removed_at' => time()]);
                }
                break;
        }
    }
}
