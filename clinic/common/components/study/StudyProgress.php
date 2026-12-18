<?php
// namespace common\components\pacs

declare(strict_types=1);

namespace common\components\study;

use Medportal\PortalLink\Sync\PortalCommand;
use common\models\Patient;
use common\models\PatientStudyApproval;
use Medportal\PortalLink\Models\PortalOutbox;
use common\models\StudyArchive;

/**
 * Ход подготовки исследования для пациента (скачивание из PACS, обработка, пакование, выгрузка, передача на портал) в виде, общем для
 * карточки мед.администратора и API: состояние передачи на портал и готовая цепочка шагов (`StudyPipeline`).
 */
final class StudyProgress
{
    /**
     * Состояние передачи исследований на портал: study_iuid => queued | sent | dead | old. «Передано» засчитывается только если последняя команда
     * несла статус «ready» (иначе это старое «готовится», а команда с архивом ещё впереди — old).
     *
     * @param array<int,array<string,mixed>> $studies строки исследований (PacsStudyFinder::forPatient)
     * @return array<string,string>
     */
    public static function delivery(array $studies): array
    {
        $keys = [];
        foreach ($studies as $st) {
            $keys[] = 'study:' . $st['study_iuid'];
        }
        if ($keys === []) {
            return [];
        }
        $out = [];
        foreach (PortalOutbox::find()->select(['id', 'entity_key', 'status', 'payload'])->where(['entity_key' => $keys, 'type' => PortalCommand::STUDY_UPSERT])->orderBy(['id' => SORT_ASC])->asArray()->all() as $r) {
            $payload = json_decode((string) $r['payload'], true);
            $status = (string) $r['status'];
            if ($status === 'sent' && (!is_array($payload) || ($payload['status'] ?? null) !== 'ready')) {
                $status = 'old';
            }
            $out[substr((string) $r['entity_key'], 6)] = $status; // последняя по id перекрывает прежние
        }

        return $out;
    }

    /**
     * Цепочка шагов подготовки одного исследования (StudyPipeline::steps). Наличие файла в хранилище здесь не проверяется (это обращение к хранилищу
     * на каждое исследование): шаги показывают то, что записано воркерами.
     *
     * @param array<string,mixed> $st строка исследования: job, archive, decision
     * @return array{steps:array<int,array{0:string,1:string,2:string}>,overall:string,overallState:string,percent:int,current:string,step:?array}
     */
    public static function pipeline(array $st, ?string $delivery): array
    {
        $job = isset($st['job']) ? $st['job']->attributes : null;
        $ar = isset($st['archive']) ? $st['archive']->attributes : null;

        return StudyPipeline::steps($job, $ar, $delivery === 'old' ? null : $delivery, ($st['decision'] ?? null) === 'approved');
    }

    /**
     * Исследования пациента с заданием, архивом и решением — только из базы (без обращения к PACS): для частого опроса хода подготовки.
     *
     * @param string[] $uids study_iuid нужных исследований
     * @return array<int,array{study_iuid:string,job:?StudyTaskJob,archive:?StudyArchive,decision:?string}>
     */
    public static function forStudies(Patient $patient, array $uids): array
    {
        $uids = array_values(array_unique(array_filter($uids, static fn ($u): bool => is_string($u) && preg_match('/^[0-9.]{1,128}$/', $u) === 1)));
        if ($uids === []) {
            return [];
        }
        $decisions = PatientStudyApproval::forPatient((int) $patient->id);
        $latest = self::latestFor((int) $patient->id, $uids); // задание прежнего пути или ход задачи архива — в одном виде
        $out = [];
        foreach ($uids as $uid) {
            $out[] = [
                'study_iuid' => $uid,
                'job' => $latest[$uid]['job'] ?? null,
                'archive' => $latest[$uid]['archive'] ?? null,
                'decision' => isset($decisions[$uid]) ? $decisions[$uid]->decision : null,
            ];
        }

        return $out;
    }

    /**
     * То, что меняется по ходу подготовки, в виде для API и живых событий: job, pipeline (общий процент, шаги, идущий шаг), archive.
     *
     * @param array $st исследование (job, archive, decision)
     */
    public static function payload(array $st, ?string $delivery): array
    {
        $job = $st['job'] ?? null;
        $ar = $st['archive'] ?? null;
        $pipe = self::pipeline($st, $delivery);

        return [
            'job' => $job === null ? null : ['status' => (string) $job->status, 'status_label' => StudyTaskJob::statusLabels()[(string) $job->status] ?? (string) $job->status, 'error' => $job->error === null ? null : \common\components\i18n\Tr::out($job->error), 'warning' => $job->warningText() !== '' ? $job->warningText() : null],
            'pipeline' => [
                'overall' => $pipe['overall'],
                'state' => $pipe['overallState'], // active | wait | done | error | skip | idle
                'percent' => (int) $pipe['percent'],
                'waiting' => (string) $pipe['current'], // что ждёт (для состояния wait)
                'steps' => array_map(static fn (array $x): array => ['name' => $x[0], 'state' => $x[1], 'note' => $x[2]], $pipe['steps']),
                'current' => $pipe['step'] === null ? null : ['name' => $pipe['step']['name'], 'count' => $pipe['step']['count'] ?? null, 'percent' => $pipe['step']['percent'] === null ? null : (int) $pipe['step']['percent']],
                'error' => self::firstError($st),
            ],
            'archive' => $ar === null ? null : [
                'status' => (string) $ar->status,
                'upload_status' => (string) $ar->upload_status,
                'progress' => $ar->progress !== null ? (int) $ar->progress : null,
                'upload_progress' => $ar->upload_progress !== null ? (int) $ar->upload_progress : null,
                'size' => $ar->size !== null ? (int) $ar->size : null,
                'expires_at' => $ar->expires_at !== null ? (int) $ar->expires_at : null,
                'retention_state' => $ar->retention_state,
                'open_count' => (int) $ar->open_count,
                'error' => StudyPipeline::visibleError($ar->error ?? $ar->upload_error),
            ],
        ];
    }

    /** Первая ошибка цепочки (текст) или null. */
    public static function firstError(array $st): ?string
    {
        return StudyPipeline::firstError(isset($st['job']) ? $st['job']->attributes : null, isset($st['archive']) ? $st['archive']->attributes : null);
    }

    /**
     * Ход и архив исследований пациента для карточки, API и живых: study_iuid => ['job' => ход задачи последнего архива в виде задания (StudyTaskJob)
     * или null (архив сделан до задач или задачу уже убрала уборка), 'archive' => последний архив].
     *
     * @param string[] $iuids
     * @return array<string,array{job:?StudyTaskJob,archive:?StudyArchive}>
     */
    public static function latestFor(int $patientId, array $iuids): array
    {
        $latest = StudyArchive::latestByStudy($patientId);
        $out = [];
        foreach ($iuids as $uid) {
            $last = $latest[$uid] ?? null;
            $task = $last?->task();
            $out[$uid] = ['job' => $task !== null ? new StudyTaskJob($task) : null, 'archive' => $last];
        }

        return $out;
    }
}
