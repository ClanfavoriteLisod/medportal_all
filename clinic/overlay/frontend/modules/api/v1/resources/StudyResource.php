<?php
// namespace frontend\modules\api\v1\resources

namespace frontend\modules\api\v1\resources;

use common\components\pacs\StudyProgress;

/** Исследование пациента в ответах API: данные PACS, решение мед.администратора, ход подготовки и состояние архива. */
final class StudyResource
{
    /**
     * @param array $st строка исследования из PacsStudyFinder::forPatient (с решением, размером, заданием и архивом)
     */
    public static function row(array $st, ?array $delivery = null): array
    {
        $delivery ??= StudyProgress::delivery([$st]);
        $size = $st['size'] ?? null;

        $row = [
            'study_iuid' => (string) $st['study_iuid'],
            'study_datetime' => $st['study_datetime'] ?? null,
            'modality' => $st['mods_in_study'] ?? null,
            'description' => $st['study_desc'] ?? null,
            'created_time' => $st['created_time'] ?? null,
            'institution' => array_values((array) ($st['institution'] ?? [])),
            'added_by' => array_values((array) ($st['added_by'] ?? [])),
            'pat_id' => isset($st['pat_id']) ? (string) $st['pat_id'] : null,
            'pat_name' => isset($st['pat_name']) ? trim((string) $st['pat_name']) : null,
            'pat_birthdate' => $st['pat_birthdate'] ?? null,
            'dob_state' => $st['dob_state'] ?? null,
            'external' => !empty($st['external']),
            'body_part' => is_array($st['body_part'] ?? null) ? implode('; ', $st['body_part']) : ($st['body_part'] ?? null),
            'num_series' => (int) ($st['num_series'] ?? 0),
            'num_instances' => (int) ($st['num_instances'] ?? 0),
            'servers' => array_values(array_map('strval', array_column($st['servers'] ?? [], 'name'))), // серверы PACS, где есть исследование
            'decision' => $st['decision'] ?? null,
            'decided_at' => isset($st['decided_at']) ? (int) $st['decided_at'] : null,
            'size' => $size === null ? null : ['bytes' => (int) $size->bytes, 'files' => (int) $size->files_count, 'instances' => (int) $size->instances_count],
        ] + self::progress($st, $delivery[(string) $st['study_iuid']] ?? null);
        // что можно сделать с архивом именно этому сотруднику — по тем же правилам, что кнопки карточки на основном портале
        if ($row['archive'] !== null) {
            $ar = $st['archive'];
            $system = (bool) \Yii::$app->user->can('manageSystem');
            $gone = \common\components\pacs\ArchiveUploadService::isExpired($ar->expires_at !== null ? (int) $ar->expires_at : null, time());
            $row['archive']['can_rebuild'] = $system || $ar->retention_state === 'deleted' || $gone; // IT — всегда; медадминистратор — когда архива фактически нет для пациента
            $row['archive']['can_delete'] = $system; // удалять архив может только IT
        }

        if ($row['archive'] === null) {
            $rm = \common\models\HistoryWorkerArchive::retentionRemoval((int) ($st['patient_id'] ?? 0), (string) $st['study_iuid']);
            $row['archive_removed_at'] = $rm === null ? null : (int) $rm->removed_at; // архив удалён воркером по сроку хранения
        }

        return $row;
    }

    /**
     * Только то, что меняется по ходу подготовки: задание, ход (pipeline) и состояние архива. Лёгкий ответ для частого опроса: данные из базы, без
     * обращения к PACS (см. StudiesController::actionProgress).
     *
     * @param array $st исследование (job, archive, decision)
     */
    public static function progress(array $st, ?string $delivery): array
    {
        return StudyProgress::payload($st, $delivery);
    }
}
