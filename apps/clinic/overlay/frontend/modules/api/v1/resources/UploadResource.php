<?php
// namespace frontend\modules\api\v1\resources

namespace frontend\modules\api\v1\resources;

use common\components\i18n\Tr;
use common\components\storage\StorageRegistry;
use common\components\upload\UploadRules;
use common\components\upload\UploadStatus;
use Yii;
use common\models\PatientUpload;

/** Отправка пациента («Від пацієнтів») в ответах API: что прислано, состояние, отчёт проверки и доступные сейчас действия. Пароль архива — только в карточке (`withPassword`). */
final class UploadResource
{
    /**
     * @param string|null $patientName ФИО пациента для списка
     * @param int|null $documentId документ пациента, созданный из принятой отправки (файл — GET /documents/{id}/file)
     */
    public static function row(PatientUpload $u, ?string $patientName = null, ?int $documentId = null, bool $withPassword = false): array
    {
        $rep = $u->report();
        $open = in_array($u->status, [UploadStatus::REVIEW, UploadStatus::ACCEPTED], true);
        $row = [
            'id' => (int) $u->id,
            'patient' => ['id' => $u->patient_id !== null ? (int) $u->patient_id : null, 'name' => $patientName, 'moid' => $u->moid],
            'kind' => (string) $u->kind,
            'filename' => (string) $u->filename,
            'download_name' => $u->fileName(),
            'size' => (int) $u->size,
            'normalized_size' => !empty($rep['normalized']) ? (int) $u->result_size : null,
            'status' => ['code' => (string) $u->status, 'label' => $u->statusLabel()],
            'doc_type' => $u->doc_type,
            'doc_type_label' => $u->kind === UploadStatus::KIND_DOCUMENT && $u->doc_type && isset(UploadRules::DOC_TYPES[$u->doc_type]) ? UploadRules::label(UploadRules::DOC_TYPES, (string) $u->doc_type) : null,
            'doc_date' => $u->doc_date,
            'modality' => $u->modality,
            'modality_label' => $u->modality && isset(UploadRules::MODALITIES[$u->modality]) ? UploadRules::label(UploadRules::MODALITIES, (string) $u->modality) : null,
            // где лежит файл: на сервере клиники (local_path) или в буфере-хранилище
            'on_server' => $u->hasFile() && (bool) $u->local_path,
            'storage_label' => $u->hasFile() && !$u->local_path && $u->storage_code !== null ? StorageRegistry::label($u->storage_code) : null,
            'target' => $u->kind === UploadStatus::KIND_STUDY ? 'PACS' : Yii::t('medadmin', 'МИС'),
            'clinic_name' => $u->clinic_name,
            'comment' => $u->comment,
            'reason' => $u->reason === null ? null : Tr::out($u->reason),
            'error' => $u->error === null ? null : Tr::out($u->error),
            'rejected_by_admin' => $u->rejectedByAdmin(),
            'has_archive_password' => !$u->rejectedByAdmin() && $u->plainPassword() !== null,
            'portal_informed' => (int) $u->result_sent === 1,
            'document_id' => $documentId,
            'preview_mime' => $u->previewMime(),
            'file_available' => $u->hasFile(),
            'file_until' => $u->keepUntil(),
            'patient_removed_at' => $u->patient_removed_at !== null ? (int) $u->patient_removed_at : null,
            'study_uid' => $u->patient_id !== null ? $u->studyUid() : null,
            'identity_issues' => array_map(static fn ($w): string => Tr::out((string) $w), $u->identityIssues()),
            'report' => $rep === [] ? null : self::translateReport($rep),
            'uploaded_at' => (int) ($u->uploaded_at ?: $u->created_at),
            'decided_at' => $u->decided_at !== null ? (int) $u->decided_at : null,
            // что можно сделать прямо сейчас (как кнопки на странице)
            'actions' => [
                'download' => $u->canFetch(),
                'view' => $u->canFetch() && $u->previewMime() !== null,
                'accept' => $u->status === UploadStatus::REVIEW,
                'reject' => $open,
                'restore' => $u->rejectedByAdmin(),
                'done' => $u->status === UploadStatus::ACCEPTED,
                'delete' => false, // записи остаются историей, файл убирает воркер по сроку
            ],
        ];
        if ($withPassword) {
            $row['archive_password'] = !$u->rejectedByAdmin() ? $u->plainPassword() : null;
        }

        return $row;
    }

    /** Предупреждения и ошибки отчёта проверки (хранятся по-русски) — на языке пользователя. */
    private static function translateReport(array $rep): array
    {
        foreach (['warnings', 'errors'] as $k) {
            if (isset($rep[$k]) && is_array($rep[$k])) {
                $rep[$k] = array_map(static fn ($w): string => Tr::out((string) $w), $rep[$k]);
            }
        }

        return $rep;
    }
}
