<?php

declare(strict_types=1);

namespace common\components\pacs;

use Medportal\Tasks;
use common\components\pacs\steps\StudyArchiveTemplate;
use common\models\PacsDownloadJob;
use common\models\Patient;
use common\models\StudyArchive;
use Yii;

/**
 * Архив подтверждённого исследования для портала — задачей (spec/TASKS.md, задача #1): запуск, отмена и ход вместе с архивами прежнего пути.
 * Архив задачи создаётся сразу (пароль, ссылка на задачу); его шаги — скачивание, сжатие, DICOMDIR, просмотрщик, упаковка, хранилище, портал.
 * Пока задачи нет (пакет tasks не подключён) — прежний путь: задание скачивания и воркеры pacs-download → archive-builder → archive-upload.
 */
final class StudyTasks
{
    /** Шаблон задачи подключён (иначе — прежний путь). */
    public static function enabled(): bool
    {
        return class_exists(Tasks\Engine::class) && Tasks\Registry::template(StudyArchiveTemplate::KIND) !== null;
    }

    /**
     * Подготовить архив подтверждённого исследования: новая задача. Ничего не делает, если архив уже готовится или готов;
     * задача с ошибкой — повторяется. Без пакета tasks — задание скачивания прежнего пути.
     *
     * @param array<string,mixed> $st строка исследования PACS (study_iuid, server_id, num_instances, study_datetime, mods_in_study, study_desc, pat_id)
     */
    public static function start(Patient $patient, array $st, ?int $userId): void
    {
        $iuid = (string) $st['study_iuid'];
        if (!self::enabled()) {
            PacsDownloadJob::enqueue($iuid, (int) $patient->id, $userId, isset($st['server_id']) ? (int) $st['server_id'] : null, $st);

            return;
        }
        $busyJob = PacsDownloadJob::find()->where(['study_iuid' => $iuid, 'profile' => PrepareProfile::PORTAL, 'status' => [PacsDownloadJob::QUEUED, PacsDownloadJob::RUNNING, PacsDownloadJob::DOWNLOADED, PacsDownloadJob::COMPRESSING, PacsDownloadJob::COMPRESSED, PacsDownloadJob::PREPARING]])->exists();
        if ($busyJob) {
            return; // готовится прежним путём — доделают прежние воркеры
        }
        $latest = StudyArchive::find()->where(['patient_id' => $patient->id, 'study_iuid' => $iuid])->orderBy(['id' => SORT_DESC])->one();
        if ($latest !== null && $latest->retention_state !== 'deleted') {
            $task = $latest->task();
            if ($task !== null && $task->status === Tasks\Models\Task::ACTIVE) {
                return; // уже готовится
            }
            if ($task !== null && $task->status === Tasks\Models\Task::ERROR) {
                Tasks\Engine::retry($task); // подтвердили снова после ошибки — пробуем ещё раз с шага, где остановились

                return;
            }
            if ($latest->status !== StudyArchive::ERROR && $latest->upload_status !== StudyArchive::UP_ERROR) {
                return; // архив есть (готов или выгружается прежним путём): заново — только кнопкой «Создать заново»
            }
        }
        self::create($patient, $st, $userId);
    }

    /** Новая задача и запись архива (пароль создаётся здесь и хранится зашифрованным). */
    public static function create(Patient $patient, array $st, ?int $userId): Tasks\Models\Task
    {
        $iuid = (string) $st['study_iuid'];
        $label = self::label($st);
        $tx = Yii::$app->db->beginTransaction();
        try {
            $a = new StudyArchive([
                'job_id' => null, 'patient_id' => (int) $patient->id, 'study_iuid' => $iuid,
                'status' => StudyArchive::QUEUED, 'attempts' => 0, 'created_at' => time(),
            ]);
            $a->password = \common\components\security\SecretBox::encrypt(ArchivePassword::generate((int) Yii::$app->settings->get('archive.password_length')));
            $a->save(false);
            $task = Tasks\Engine::create(StudyArchiveTemplate::KIND, [
                'patient_id' => (int) $patient->id, 'created_by' => $userId, 'ref_type' => 'study_archive', 'ref_id' => (int) $a->id, 'title' => mb_strimwidth($label, 0, 255, '…'),
            ], [[
                'study_iuid' => $iuid, 'pacs_server_id' => isset($st['server_id']) ? (int) $st['server_id'] : null,
                'units' => (int) ($st['num_instances'] ?? 0) ?: null, 'label' => $label,
            ]]);
            $a->updateAttributes(['task_id' => (int) $task->id]);
            $tx->commit();
        } catch (\Throwable $e) {
            $tx->rollBack();
            throw $e;
        }

        return $task;
    }

    /** Отменить задачи архива исследования, которые ещё идут (публикацию отменили, архив удаляют или создают заново). */
    public static function cancel(int $patientId, string $iuid, string $reason): void
    {
        if (!class_exists(Tasks\Engine::class)) {
            return;
        }
        $ids = StudyArchive::find()->select('task_id')->where(['patient_id' => $patientId, 'study_iuid' => $iuid])->andWhere(['not', ['task_id' => null]])->column();
        foreach (Tasks\Models\Task::find()->where(['id' => $ids, 'status' => [Tasks\Models\Task::ACTIVE, Tasks\Models\Task::ERROR]])->all() as $task) {
            Tasks\Engine::cancel($task, $reason);
        }
    }

    /**
     * Ход и архив исследований пациента по обоим путям: study_iuid => ['job' => задание прежнего пути или StudyTaskJob задачи, 'archive' => архив].
     * Архив задачи берётся, если он последний у исследования; иначе — задание скачивания (профиль кабинета пациента) и его архив.
     *
     * @param string[] $iuids
     * @return array<string,array{job:PacsDownloadJob|StudyTaskJob|null,archive:?StudyArchive}>
     */
    public static function latestFor(int $patientId, array $iuids): array
    {
        if ($iuids === []) {
            return [];
        }
        $jobs = PacsDownloadJob::latestFor($iuids);
        $byJob = StudyArchive::forJobs(array_map(static fn ($j): int => (int) $j->id, $jobs));
        $latest = StudyArchive::latestByStudy($patientId);
        $out = [];
        foreach ($iuids as $uid) {
            $last = $latest[$uid] ?? null;
            if ($last !== null && $last->task_id !== null && ($last->job_id === null)) {
                $task = $last->task();
                $out[$uid] = ['job' => $task !== null ? new StudyTaskJob($task) : null, 'archive' => $last];
                continue;
            }
            $job = $jobs[$uid] ?? null;
            $out[$uid] = ['job' => $job, 'archive' => $job !== null ? ($byJob[(int) $job->id] ?? null) : null];
        }

        return $out;
    }

    /** «2023-12-29 MR · описание». */
    public static function label(array $st): string
    {
        $date = substr((string) ($st['study_datetime'] ?? ''), 0, 10);
        $mod = trim((string) ($st['mods_in_study'] ?? ''));

        return trim(implode(' ', array_filter([$date, $mod, trim((string) ($st['study_desc'] ?? ''))], static fn ($v) => $v !== '')));
    }
}
