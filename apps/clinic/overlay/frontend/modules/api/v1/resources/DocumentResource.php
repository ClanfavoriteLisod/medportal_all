<?php
// namespace frontend\modules\api\v1\resources

namespace frontend\modules\api\v1\resources;

use common\models\PatientDocument;
use common\models\PatientDocumentVersion;

/** Документ пациента в ответах API: данные, состояние публикации (код и подпись), привязки к исследованиям, версии файла. */
final class DocumentResource
{
    /**
     * @param array{0:string,1:string} $status состояние публикации (DocumentStatus::status)
     * @param string[] $studies Study UID, к которым документ прикреплён
     * @param PatientDocumentVersion[] $versions прежние версии файла (текущая версия — в самом документе)
     */
    public static function row(PatientDocument $d, array $status, array $studies = [], array $versions = []): array
    {
        return [
            'id' => (int) $d->id,
            'uid' => (string) $d->uid,
            'patient_id' => (int) $d->patient_id,
            'doc_type' => (string) $d->doc_type,
            'doc_date' => (string) $d->doc_date,
            'comment' => $d->comment,
            'filename' => (string) $d->filename,
            'mime' => (string) $d->mime,
            'size' => (int) $d->size,
            'version' => (int) $d->version,
            'published' => (bool) $d->published,
            'status' => ['code' => $status[0], 'label' => $status[1]],
            'cloud_current' => $d->cloudCurrent(),
            'can_reupload' => $d->retention_state === 'deleted' || ($d->cloudCurrent() && (string) $d->storage_code !== '' && $d->storage_code !== \common\components\storage\StorageRegistry::codeFor('document')),
            'source' => (string) $d->source,
            'studies' => array_values($studies),
            'uploaded_at' => (int) $d->uploaded_at,
            'expires_at' => $d->expires_at !== null ? (int) $d->expires_at : null,
            'open_count' => (int) $d->open_count,
            'last_open_at' => $d->last_open_at !== null ? (int) $d->last_open_at : null,
            'versions' => array_map(static fn (PatientDocumentVersion $v): array => [
                'version' => (int) $v->version,
                'filename' => (string) $v->filename,
                'mime' => (string) $v->mime,
                'size' => (int) $v->size,
                'uploaded_at' => (int) $v->uploaded_at,
            ], $versions),
        ];
    }
}
