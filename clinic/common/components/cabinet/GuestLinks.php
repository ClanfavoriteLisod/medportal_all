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
 * Ссылки на исследование (spec/GUEST-LINKS.md). Ссылка клиники — одна на пару «пациент + исследование», выдаётся при первом подтверждении
 * и не меняется никогда: буклет можно печатать сразу, пока архив готовится («Готовится» по ссылке), напечатанный буклет работает всегда.
 * Срок у ссылки клиники свой не задаётся — по ней видно исследование, пока оно подтверждено и архив хранится. Кабинет — все исследования
 * в одном месте, ссылка — одно исследование и его документы (мини-портал).
 * Скрыли исследование или сняли решение — suspend(): ссылки (клиники и пациента) приостанавливаются, портал удаляет исследование и ссылки.
 * Подтвердили снова — resume(): ссылка клиники и не закрытые пациентом и не истёкшие ссылки пациента выдаются порталу снова.
 * На портал уходит только SHA-256 ключа ссылки клиники (share.issue); сам ключ хранится зашифрованным в `portal_share` (source = clinic).
 */
final class GuestLinks
{
    /** «Без срока» для самой записи ссылки: срок определяет архив исследования (то же значение, что на портале). */
    public const NO_EXPIRY = 2147483647;

    /** Ссылки выдаёт, приостанавливает и возвращает система (следом за решением сотрудника или выкладкой): в журнале — «авто». */
    private static function event(int $patientId, string $studyUid, string $action, string $detail): void
    {
        PatientEvent::auto(static fn () => PatientEvent::study($patientId, $studyUid, $action, $detail));
    }

    /** Доступна ли выдача ссылок: нужен настроенный сервер портала. */
    public static function enabled(): bool
    {
        return PortalServer::current() !== null;
    }

    /** Действующая ссылка клиники на исследование (не приостановлена) или null. */
    public static function active(int $patientId, string $studyUid): ?PortalShare
    {
        $s = self::clinicLink($patientId, $studyUid);

        return $s !== null && $s->revoked_at === null && $s->suspended_at === null ? $s : null;
    }

    /** Запись ссылки клиники на исследование (в любом состоянии) или null: она одна на пару, у прежних версий могло быть несколько — берём последнюю с ключом. */
    private static function clinicLink(int $patientId, string $studyUid): ?PortalShare
    {
        return PortalShare::find()->where(['patient_id' => $patientId, 'study_uid' => $studyUid, 'source' => 'clinic'])->andWhere(['not', ['key_enc' => null]])
            ->orderBy(['id' => SORT_DESC])->one();
    }

    /**
     * Ссылка клиники на исследование: действующая — вернуть её; приостановленная или закрытая прежней версией — та же ссылка выдаётся порталу снова;
     * нет — выдать новую (один раз на пару). Без настроенного портала — null.
     */
    public static function ensure(Patient $patient, string $studyUid): ?PortalShare
    {
        if (!self::enabled()) {
            return null;
        }
        $link = self::clinicLink((int) $patient->id, $studyUid);
        if ($link !== null && $link->revoked_at === null && $link->suspended_at === null) {
            return $link;
        }
        if ($link !== null && ($key = $link->key()) !== null) {
            // команда порталу и запись — одной транзакцией: не бывает ссылки, о которой портал не узнает, и наоборот
            return Yii::$app->db->transaction(static function () use ($patient, $studyUid, $link, $key): ?PortalShare {
                if (!PortalPublisher::shareIssue((int) $patient->id, $studyUid, AccessKey::hash($key))) {
                    return null;
                }
                $link->updateAttributes(['revoked_at' => null, 'suspended_at' => null]);
                self::event((int) $patient->id, $studyUid, 'guest_link', Tr::src('ссылка на исследование снова действует (прежняя)'));

                return $link;
            });
        }
        $key = AccessKey::generate();
        $hash = AccessKey::hash($key);
        $now = time();

        return Yii::$app->db->transaction(static function () use ($patient, $studyUid, $key, $hash, $now): ?PortalShare {
            if (!PortalPublisher::shareIssue((int) $patient->id, $studyUid, $hash)) {
                return null;
            }
            $share = new PortalShare(['patient_id' => (int) $patient->id, 'study_uid' => $studyUid, 'source' => 'clinic', 'tag' => substr($hash, 0, 8), 'key_enc' => SecretBox::encrypt($key), 'created_at' => $now, 'expires_at' => self::NO_EXPIRY]);
            $share->save(false);
            self::event((int) $patient->id, $studyUid, 'guest_link', Tr::src('выдана ссылка на исследование'));

            return $share;
        });
    }

    /**
     * Исследование скрыто или решение снято: действующие ссылки на него (клиники и пациента) приостанавливаются, портал удаляет исследование
     * и все ссылки на него. Ключи остаются в клинике — resume() вернёт ссылки.
     */
    public static function suspend(Patient $patient, string $studyUid): void
    {
        $now = time();
        $n = PortalShare::updateAll(['suspended_at' => $now], ['and', ['patient_id' => $patient->id, 'study_uid' => $studyUid, 'revoked_at' => null, 'suspended_at' => null], ['>', 'expires_at', $now]]);
        PortalPublisher::studyDeleted($patient, $studyUid);
        if ($n > 0) {
            self::event((int) $patient->id, $studyUid, 'share_suspend', Tr::fmt('ссылки на исследование приостановлены ({n}): исследование скрыто', ['n' => $n]));
        }
    }

    /**
     * Исследование подтверждено (снова): ссылка клиники (ensure) и приостановленные ссылки пациента. Ссылка пациента возвращается со своим
     * сроком, если он не истёк и ключ есть в клинике; иначе она закрывается — пациент создаст новую.
     */
    public static function resume(Patient $patient, string $studyUid): void
    {
        self::ensure($patient, $studyUid);
        if (!self::enabled()) {
            return;
        }
        $back = 0;
        $lost = 0;
        foreach (PortalShare::find()->where(['patient_id' => $patient->id, 'study_uid' => $studyUid, 'revoked_at' => null])->andWhere(['<>', 'source', 'clinic'])
            ->andWhere(['not', ['suspended_at' => null]])->all() as $s) {
            $key = $s->key();
            if ($key === null || (int) $s->expires_at <= time() || substr(AccessKey::hash($key), 0, 8) !== (string) $s->tag) {
                $s->updateAttributes(['revoked_at' => time(), 'suspended_at' => null]);
                $lost++;
                continue;
            }
            if (PortalPublisher::shareIssue((int) $patient->id, $studyUid, AccessKey::hash($key), ['expires_at' => (int) $s->expires_at, 'key' => $key])) {
                $s->updateAttributes(['suspended_at' => null]);
                $back++;
            }
        }
        if ($back + $lost > 0) {
            self::event((int) $patient->id, $studyUid, 'share_resume', Tr::fmt('ссылки пациента на исследование: снова действуют {back}, закрыты (срок истёк или нет ключа) {lost}', ['back' => $back, 'lost' => $lost]));
        }
    }

    /**
     * Выдать порталу снова действующие ссылки исследования — те же ключи (portal/resync): ссылку клиники и ссылки пациента со сроком и ключом.
     * Портал по известному отпечатку снимает закрытие (spec/GUEST-LINKS.md); так чинится портал, который потерял ссылки или закрыл их прежней версией.
     */
    public static function resend(Patient $patient, string $studyUid): int
    {
        if (!self::enabled()) {
            return 0;
        }
        $n = 0;
        foreach (PortalShare::find()->where(['patient_id' => $patient->id, 'study_uid' => $studyUid, 'revoked_at' => null, 'suspended_at' => null])
            ->andWhere(['>', 'expires_at', time()])->andWhere(['not', ['key_enc' => null]])->all() as $s) {
            $key = $s->key();
            if ($key === null || substr(AccessKey::hash($key), 0, 8) !== (string) $s->tag) {
                continue;
            }
            $ok = (string) $s->source === 'clinic' ? PortalPublisher::shareIssue((int) $patient->id, $studyUid, AccessKey::hash($key))
                : PortalPublisher::shareIssue((int) $patient->id, $studyUid, AccessKey::hash($key), ['expires_at' => (int) $s->expires_at, 'key' => $key]);
            $n += $ok ? 1 : 0;
        }

        return $n;
    }

    /**
     * Догоняет ссылки: подтверждённым исследованиям без действующей ссылки клиники (подтверждены до появления постоянных ссылок) выдаёт её.
     * Идемпотентно и дёшево, вызывается при открытии карточки пациента.
     */
    public static function ensureAll(Patient $patient): void
    {
        if (!self::enabled()) {
            return;
        }
        $approved = PatientStudyApproval::find()->select('study_iuid')->where(['patient_id' => $patient->id, 'decision' => PatientStudyApproval::APPROVED])->column();
        if ($approved === []) {
            return;
        }
        $have = PortalShare::find()->select('study_uid')->where(['patient_id' => $patient->id, 'source' => 'clinic', 'revoked_at' => null, 'suspended_at' => null, 'study_uid' => $approved])
            ->andWhere(['not', ['key_enc' => null]])->column();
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
        foreach (PortalShare::find()->where(['patient_id' => $patientId, 'source' => 'clinic', 'study_uid' => array_keys($approvals)])->andWhere(['not', ['key_enc' => null]])->orderBy(['id' => SORT_ASC])->all() as $sh) {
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
                'state' => $gone ? 'expired' : ($sh->revoked_at !== null ? 'closed' : ($sh->suspended_at !== null ? 'suspended' : 'active')),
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
