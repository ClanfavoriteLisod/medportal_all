<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\Tr;
use common\components\security\SecretBox;
use common\components\sync\AccessKey;
use common\components\sync\PortalPublisher;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PortalServer;
use common\models\PortalShare;
use common\models\PatientStudyApproval;
use common\models\StudyArchive;
use Yii;

/**
 * Ссылка клиники на исследование: одна на каждое подтверждённое и выгруженное исследование, с кабинетом пациента или без. Логика та же, что у кабинета:
 * исследование подтверждено и архив выгружен — ссылка есть (её создаёт PortalPublisher::archiveReady, а у уже выгруженных — ensureAll при открытии карточки);
 * срок ссылки — срок хранения архива (отдельного срока нет), по его истечении ссылка показывает, что срок хранения вышел. Кабинет — удобный способ
 * получить все исследования в одном месте, ссылка — одно исследование и его документы («урезанный» портал, мини-портал «поделиться»).
 * На портал уходит только SHA-256 ключа (команда share.issue), сам ключ хранится зашифрованным в `portal_share` (source = clinic). Дубликатов нет:
 * на исследование хранится одна ссылка клиники, при выдаче новой (например, после «Создать заново» с удалением) прежняя убирается.
 */
final class GuestLinks
{
    /** «Без срока» для самой записи ссылки: срок определяет архив исследования (то же значение, что на портале). */
    public const NO_EXPIRY = 2147483647;

    /** Доступна ли выдача ссылок: нужен настроенный сервер портала. */
    public static function enabled(): bool
    {
        return PortalServer::current() !== null;
    }

    /** Действующая ссылка клиники на исследование или null. */
    public static function active(int $patientId, string $studyUid): ?PortalShare
    {
        return PortalShare::find()->where(['patient_id' => $patientId, 'study_uid' => $studyUid, 'source' => 'clinic', 'revoked_at' => null])
            ->orderBy(['id' => SORT_DESC])->one();
    }

    /**
     * Есть действующая ссылка — вернуть её, иначе выдать (прежние записи ссылок клиники на это исследование убираются, портал закроет прежнюю).
     * Без настроенного портала — null.
     */
    public static function ensure(Patient $patient, string $studyUid): ?PortalShare
    {
        if (!self::enabled()) {
            return null;
        }
        $existing = self::active((int) $patient->id, $studyUid);
        if ($existing !== null) {
            return $existing;
        }
        $key = AccessKey::generate();
        $hash = AccessKey::hash($key);
        $now = time();
        // команда порталу и запись ссылки — одной транзакцией: не бывает ссылки, о которой портал не узнает, и наоборот
        return Yii::$app->db->transaction(static function () use ($patient, $studyUid, $key, $hash, $now): ?PortalShare {
            if (!PortalPublisher::shareIssue((int) $patient->id, $studyUid, $hash)) {
                return null;
            }
            PortalShare::deleteAll(['patient_id' => $patient->id, 'study_uid' => $studyUid, 'source' => 'clinic']);
            $share = new PortalShare(['patient_id' => (int) $patient->id, 'study_uid' => $studyUid, 'source' => 'clinic', 'tag' => substr($hash, 0, 8), 'key_enc' => SecretBox::encrypt($key), 'created_at' => $now, 'expires_at' => self::NO_EXPIRY]);
            $share->save(false);
            PatientEvent::study((int) $patient->id, $studyUid, 'guest_link', Tr::src('выдана ссылка на исследование'));

            return $share;
        });
    }

    /**
     * Догоняет ссылки: подтверждённым исследованиям с готовым архивом, у которых ссылки нет (выгружены до появления ссылок), выдаёт ссылку.
     * Идемпотентно и дёшево, вызывается при открытии карточки пациента.
     */
    public static function ensureAll(Patient $patient): void
    {
        if (!self::enabled()) {
            return;
        }
        $A = StudyArchive::class;
        $ready = $A::find()->select('study_iuid')->where(['patient_id' => $patient->id, 'status' => $A::READY, 'upload_status' => $A::UP_DONE])
            ->andWhere(['or', ['retention_state' => null], ['<>', 'retention_state', 'deleted']])
            ->andWhere(['or', ['expires_at' => null], ['>', 'expires_at', time()]])->distinct()->column();
        if ($ready === []) {
            return;
        }
        $approved = PatientStudyApproval::find()->select('study_iuid')->where(['patient_id' => $patient->id, 'decision' => PatientStudyApproval::APPROVED, 'study_iuid' => $ready])->column();
        $have = PortalShare::find()->select('study_uid')->where(['patient_id' => $patient->id, 'source' => 'clinic', 'revoked_at' => null, 'study_uid' => $approved])->column();
        foreach (array_diff($approved, $have) as $uid) {
            self::ensure($patient, (string) $uid);
        }
    }

    /**
     * Ссылки клиники для списка в карточке: по одной на подтверждённое исследование (последняя), без дубликатов, с данными исследования. Состояние:
     * `expired` — срок хранения архива вышел (или архив удалён), `active` — ссылка действует, `closed` — закрыта.
     * Данные: modality, description, date (из решения администратора), series / images (из PACS, если строки исследований переданы),
     * archive_size (размер архива), docs — прикреплённые к исследованию документы (filename, doc_type).
     *
     * @param array<int,array<string,mixed>> $pacsStudies строки исследований PACS (PacsStudyFinder::forPatient()['studies']) для числа серий и снимков; можно не передавать
     * @return array<int,array<string,mixed>>
     */
    public static function rows(int $patientId, array $pacsStudies = []): array
    {
        $approvals = [];
        foreach (PatientStudyApproval::find()->where(['patient_id' => $patientId, 'decision' => PatientStudyApproval::APPROVED])->all() as $ap) {
            $approvals[(string) $ap->study_iuid] = $ap;
        }
        if ($approvals === []) {
            return [];
        }
        $latest = [];
        foreach (PortalShare::find()->where(['patient_id' => $patientId, 'source' => 'clinic', 'study_uid' => array_keys($approvals)])->orderBy(['id' => SORT_ASC])->all() as $sh) {
            $latest[(string) $sh->study_uid] = $sh; // последняя перезаписывает прежние
        }
        $pacs = [];
        foreach ($pacsStudies as $st) {
            $pacs[(string) ($st['study_iuid'] ?? '')] = $st;
        }
        $docs = [];
        $docRows = \common\models\PatientDocumentStudy::find()->alias('l')->select(['l.study_iuid', 'd.filename', 'd.doc_type'])
            ->innerJoin('{{%patient_document}} d', 'd.id = l.document_id')
            ->where(['d.patient_id' => $patientId, 'd.deleted_at' => null, 'l.study_iuid' => array_keys($latest)])->orderBy(['l.attached_at' => SORT_ASC])->asArray()->all();
        foreach ($docRows as $r) {
            $docs[(string) $r['study_iuid']][] = ['filename' => (string) $r['filename'], 'doc_type' => (string) $r['doc_type']];
        }
        $sizes = [];
        foreach (\common\models\PacsStudySize::find()->where(['study_iuid' => array_keys($latest)])->all() as $z) {
            $sizes[(string) $z->study_iuid] = $z;
        }
        $out = [];
        foreach ($latest as $uid => $sh) {
            $ar = StudyArchive::find()->where(['patient_id' => $patientId, 'study_iuid' => $uid])->orderBy(['id' => SORT_DESC])->one();
            $until = $ar !== null && $ar->expires_at !== null ? (int) $ar->expires_at : null;
            $gone = $ar !== null ? ($ar->retention_state === 'deleted' || ($until !== null && $until <= time()))
                : \common\models\HistoryWorkerArchive::retentionRemoval($patientId, (string) $uid) !== null; // архив удалён по сроку: ссылку не показываем; создадут архив заново — она снова действует (сама ссылка не менялась)
            $ap = $approvals[$uid];
            $out[] = [
                'share' => $sh,
                'state' => $gone ? 'expired' : ($sh->revoked_at === null ? 'active' : 'closed'),
                'until' => $until,
                'modality' => $ap->modality,
                'description' => $ap->description,
                'date' => $ap->study_datetime !== null ? substr((string) $ap->study_datetime, 0, 16) : null,
                'series' => isset($pacs[$uid]['num_series']) ? (int) $pacs[$uid]['num_series'] : null,
                'images' => isset($pacs[$uid]['num_instances']) ? (int) $pacs[$uid]['num_instances'] : (isset($sizes[$uid]) ? (int) $sizes[$uid]->instances_count : null),
                'archive_size' => $ar !== null && $ar->size !== null ? (int) $ar->size : null,
                'docs' => $docs[$uid] ?? [],
            ];
        }
        usort($out, static fn (array $x, array $y): int => (int) $y['share']->created_at <=> (int) $x['share']->created_at);

        return $out;
    }
}
