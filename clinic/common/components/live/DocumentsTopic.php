<?php
// namespace common\components\live

declare(strict_types=1);

namespace common\components\live;

use common\components\document\DocumentStatus;
use common\models\PatientDocument;
use common\models\PatientDocumentStudy;
use common\models\PatientEvent;

/**
 * Тема `docs:<ИД пациента>` — «версия» списка документов пациента: меняется при добавлении, замене, удалении, скрытии/публикации, привязке к исследованию,
 * смене статуса отправки на портал, открытии документа пациентом и новой записи в истории. Подписчик получает `{rev, count}` и при смене `rev`
 * перечитывает список (портал — блок страницы, СПА — GET /patients/{id}/documents). Активной тема считается, пока у какого-то документа идёт отправка на портал.
 */
final class DocumentsTopic implements LiveTopic
{
    /** Права, дающие доступ к теме. */
    public function permissions(): array
    {
        return ['accessMedadmin', 'accessDoctor'];
    }

    /** Допустим ли ключ темы (формат). */
    public function valid(string $key): bool
    {
        return preg_match('/^\d{1,10}$/', $key) === 1;
    }

    /** Текущее состояние ключей темы: data для подписчика и признак «следить часто». */
    public function snapshot(array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $pid = (int) $key;
            $docs = PatientDocument::find()->where(['patient_id' => $pid, 'deleted_at' => null])->orderBy(['id' => SORT_ASC])->all();
            $outbox = DocumentStatus::outboxStatuses(array_map(static fn ($d) => $d->uid, $docs));
            $links = [];
            if ($docs !== []) {
                foreach (PatientDocumentStudy::find()->where(['document_id' => array_map(static fn ($d) => $d->id, $docs)])->orderBy(['document_id' => SORT_ASC, 'study_iuid' => SORT_ASC])->all() as $l) {
                    $links[(int) $l->document_id][] = $l->study_iuid;
                }
            }
            $sig = [];
            $active = false;
            foreach ($docs as $d) {
                $st = DocumentStatus::status($d, $outbox[$d->uid] ?? null);
                $active = $active || $st[0] === 'sending';
                $sig[] = [$d->id, $d->version, (int) $d->published, $d->updated_at, $d->cloud_version, $d->cloud_uploaded_at, $d->expires_at, (int) $d->open_count, $d->filename, $d->comment, $d->doc_type, $d->doc_date, $st[0], $links[(int) $d->id] ?? []];
            }
            $events = $docs === [] ? 0 : (int) PatientEvent::find()->where(['entity' => 'document', 'patient_id' => $pid])->count();
            $out[$key] = ['data' => ['rev' => md5(json_encode([$sig, $events], JSON_UNESCAPED_UNICODE)), 'count' => count($docs)], 'active' => $active];
        }

        return $out;
    }
}
