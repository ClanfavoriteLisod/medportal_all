<?php

declare(strict_types=1);

namespace common\components\archive\steps;

use Medportal\Tasks;
use common\components\i18n\Tr;
use common\components\pacs\ArchiveViewer;
use common\components\pacs\RecompressFormat;
use common\models\PatientEvent;
use common\models\StudyArchive;
use Yii;

/**
 * Шаблон задачи «Выгрузка подтверждённого исследования» (spec/TASKS.md, раздел 4, задача #1): архив исследования для кабинета пациента.
 * Шаги исследования — скачивание, сжатие, DICOMDIR и просмотрщик (по настройкам archive.*), дальше общие: архив с паролем, хранилище, портал.
 * Результат — архив (study_archive): пароль, ключ в хранилище, срок хранения, открытия; сроки хранения работают с ним, не с задачей.
 */
final class StudyArchiveTemplate implements Tasks\Template
{
    public const KIND = 'portal_archive';

    public function title(): string
    {
        return 'Выгрузка подтверждённого исследования';
    }

    public function description(): string
    {
        return 'Архив исследования для пациента: из PACS, сжатие и просмотр по настройкам, ZIP с паролем в хранилище «Архивы исследований», передача на портал. Настройки — Модули → Исследования (archive.*).';
    }

    public function params(): array
    {
        $s = Yii::$app->settings;

        return [
            'recompress' => (string) $s->get('archive.recompress'),
            'dicomdir' => (bool) $s->get('archive.make_dicomdir'),
            'viewer' => ArchiveViewer::needsBrowser(),
        ];
    }

    public function steps(array $params): array
    {
        return [
            // ожидание разрешения врача (модуль study_hold, spec/STUDY-HOLD.md): параметр hold ставит StudyTasks::create по правилу группы
            ['kind' => 'hold.wait', 'per' => 'task', 'enabled' => !empty($params['hold']), 'why' => 'исследование не ждёт разрешения'],
            ['kind' => 'pacs.download', 'per' => 'item'],
            ['kind' => 'dicom.compress', 'per' => 'item', 'enabled' => RecompressFormat::codec((string) ($params['recompress'] ?? '')) !== null, 'why' => '«Сжимать снимки» — нет'],
            ['kind' => 'dicom.dicomdir', 'per' => 'item', 'enabled' => (bool) ($params['dicomdir'] ?? false), 'why' => '«Создавать DICOMDIR» выключено'],
            ['kind' => 'dicom.viewer', 'per' => 'item', 'enabled' => (bool) ($params['viewer'] ?? false), 'why' => 'браузерный просмотрщик выключен'],
            ['kind' => 'archive.pack', 'per' => 'task'],
            ['kind' => 'archive.upload', 'per' => 'task'],
            ['kind' => 'archive.portal', 'per' => 'task'],
        ];
    }

    public function statusChanged(Tasks\Models\Task $task): void
    {
        $a = ArchiveStepSupport::archiveOf($task);
        if ($a !== null && (int) $a->task_id !== (int) $task->id) {
            $a = null; // архив уже ведёт другая задача («Выгрузить заново»): эта его больше не трогает
        }
        switch ($task->status) {
            case Tasks\Models\Task::ACTIVE: // «Повторить»
                Tasks\Engine::setData($task, ['portal_at' => null]); // команда порталу — заново
                if ($a !== null && $a->status === StudyArchive::ERROR) {
                    $a->updateAttributes(['status' => StudyArchive::QUEUED, 'error' => null]);
                }
                if ($a !== null && $a->upload_status === StudyArchive::UP_ERROR) {
                    $a->updateAttributes(['upload_status' => StudyArchive::UP_PENDING, 'upload_error' => null]);
                }
                break;
            case Tasks\Models\Task::ERROR:
                $failed = Tasks\Models\TaskStep::find()->where(['task_id' => $task->id, 'status' => Tasks\Models\TaskStep::ERROR])->orderBy(['n' => SORT_ASC])->one();
                $kind = (string) ($failed?->kind ?? '');
                $msg = (string) ($failed?->error ?? $task->error);
                if ($a !== null && $kind === 'archive.pack') {
                    $a->status = StudyArchive::ERROR;
                    $a->error = mb_strimwidth($msg, 0, 1000, '…');
                    $a->save(false); // уведомление сотрудникам — StaffEvents::archiveSaved
                } elseif ($a !== null && $kind === 'archive.upload') {
                    $a->upload_status = StudyArchive::UP_ERROR;
                    $a->upload_error = mb_strimwidth($msg, 0, 1000, '…');
                    $a->save(false);
                } elseif (str_starts_with($kind, 'pacs.') || str_starts_with($kind, 'dicom.')) {
                    $stage = $kind === 'pacs.download' ? 'download' : ($kind === 'dicom.compress' ? 'compress' : 'prepare');
                    $iuid = (string) ($a?->study_iuid ?? '');
                    try {
                        \common\components\notify\StaffNotifier::notify('study.error', ['study' => \common\components\worker\WorkerOverview::studyTitle($iuid, ''), 'stage' => $stage, 'error' => mb_strimwidth($msg, 0, 300, '…')],
                            ['patient_id' => $task->patient_id !== null ? (int) $task->patient_id : null, 'study_iuid' => $iuid, 'dedupe' => 'study.error|task' . $task->id . '|' . $stage, 'ttl' => 3600, 'actor' => $task->created_by !== null ? (int) $task->created_by : null]);
                    } catch (\Throwable $e) {
                        Yii::warning('Уведомление о задаче архива: ' . $e->getMessage(), 'notify');
                    }
                }
                break;
            case Tasks\Models\Task::CANCELLED:
                if ($a !== null && !($a->status === StudyArchive::READY && $a->upload_status === StudyArchive::UP_DONE)) {
                    \common\components\storage\StorageCheck::dropQuietly($a->storage_key, $a->storage_code, \common\components\archive\ArchiveRemovalOwner::OWNER, (string) $a->id);
                    if ($a->path !== null && is_file((string) $a->path)) {
                        @unlink((string) $a->path);
                    }
                    $why = (string) $task->error !== '' ? (string) $task->error : Tr::src('подготовка архива отменена');
                    PatientEvent::study((int) $a->patient_id, (string) $a->study_iuid, 'archive_cancel', Tr::fmt('подготовка архива отменена: {why}', ['why' => $why]));
                    $a->remove($why);
                }
                break;
        }
    }
}
