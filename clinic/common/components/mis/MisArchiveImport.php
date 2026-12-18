<?php

declare(strict_types=1);

namespace common\components\mis;

use common\models\PatientMisCard;
use yii\db\Query;
use Medportal\Mis\PatientRecord;

/**
 * Импорт архивной (старой) МИС подразделения (spec/MIS-ARCHIVE.md; spec/PATIENT-MERGE.md, 17). Тот же интерфейс, что PatientImporter::import(),
 * им пользуются MisImportService (подразделение с archive_of), повтор и решения по проблемным карточкам.
 *
 * Единственное отличие от филиала: карточка старой МИС добавляется к нашему пациенту с тем же MOID без проверки личности (MOID те же —
 * пациента перенесли): сначала по карточке рабочей МИС своего подразделения, затем по patient.moid; объединённый — к основному. Нет у нас —
 * пропуск (пациент не создаётся). Карточка сохраняется целиком, со связью (branch_moid); на профиль не влияет (PatientMisCard::current()).
 * Связь старой МИС объединяет персоны по тем же правилам, что связь рабочей МИС: проверка личности (4.2), основная — созданная раньше,
 * «разные люди» — нет; не прошло — «Проблемные карточки МИС». Итог: processed — прочитано, updated — связано, skipped — нет у нас,
 * issues — проблемные и начатые объединения.
 */
final class MisArchiveImport
{
    public function __construct(private DbPatientRepository $repo, private int $archiveBranchId, private int $ownerBranchId)
    {
        $this->repo->source = 'archive'; // история изменений карточки (spec/PATIENT-CARD-HISTORY.md)
    }

    /**
     * @param PatientRecord[] $records
     * @return array{created:int,updated:int,merged:int,issues:int,skipped:int,errors:array<int,string>,processed:int}
     */
    /**
     * @param array{separate?:int[]} $decision решение по проблемной карточке: separate — «разные люди» с перечисленными персонами
     */
    public function import(array $records, bool $replay = false, array $decision = []): array
    {
        $stats = ['created' => 0, 'updated' => 0, 'merged' => 0, 'issues' => 0, 'skipped' => 0, 'errors' => [], 'processed' => 0];
        foreach ($records as $r) {
            try {
                $moid = trim((string) $r->misMoid);
                $patientId = $moid === '' ? null : $this->patientFor($moid);
                if ($patientId === null) {
                    $stats['skipped']++;
                } else {
                    $this->repo->saveCard($patientId, [
                        'branch_id' => $this->archiveBranchId,
                        'mis_pt_id' => $r->misPtId,
                        'moid' => $moid,
                        'branch_moid' => $link = ($r->branchMoid !== null && trim((string) $r->branchMoid) !== '' ? mb_substr(trim((string) $r->branchMoid), 0, 64) : null),
                        'fullname' => $r->fullname !== '' ? $r->fullname : null,
                        'dob' => $r->dob,
                        'sex' => $r->sex,
                        'country' => $r->country,
                        'city' => $r->city,
                        'county' => $r->county,
                        'email' => $r->email,
                        'provider_ref' => $r->providerRef,
                        'alive' => $r->alive ? 1 : 0,
                        'is_test' => $r->isTest ? 1 : 0,
                        'profit' => $r->profit === null ? null : ($r->profit ? 1 : 0),
                        'operator_id' => $r->operatorId,
                        'admin_staff_id' => $r->adminMisId,
                        'created_mis_at' => $r->createdAt,
                        'dlc' => $r->dlc,
                        'synced_at' => time(),
                        'updated_at' => time(),
                    ]);
                    $stats['updated']++;
                    $this->link($r, $patientId, $link, $replay, $decision, $stats);
                }
                $stats['processed']++;
            } catch (\Throwable $e) {
                $stats['errors'][] = "{$r->branchId}/{$r->misPtId} ({$r->misMoid}): " . $e->getMessage();
            }
        }

        return $stats;
    }

    /**
     * Связь старой МИС: персона карточки P и персона связанной карточки Q объединяются, как по связи рабочей МИС (PatientImporter).
     *
     * @param array{separate?:int[]} $decision
     */
    private function link(PatientRecord $r, int $p, ?string $link, bool $replay, array $decision, array &$stats): void
    {
        $issues = new PatientImportIssueStore();
        if (isset($decision['separate'])) { // «Отдельная персона»: связь старой МИС — не один человек
            foreach ((array) $decision['separate'] as $other) {
                if ((int) $other !== $p) {
                    PatientDistinct::mark($p, (int) $other);
                }
            }

            return;
        }
        if (!$replay) {
            $open = $issues->findBySource((int) $r->branchId, (string) $r->misPtId);
            if ($open !== null && (string) $open['status'] !== PatientImportIssueStore::STATUS_RESOLVED) {
                return; // уже на проверке / пропущена / идёт объединение — решает сотрудник или итог объединения
            }
        }
        if ($link === null) {
            return;
        }
        $owners = (new Query())->select('patient_id')->from(PatientMisCard::tableName())->where(['moid' => $link])->andWhere(PatientMisCard::current())->column();
        $owners[] = (new Query())->select('id')->from('{{%patient}}')->where(['moid' => $link, 'merged_into_id' => null])->scalar();
        foreach (array_unique(array_filter(array_map('intval', $owners))) as $q) {
            $q = (int) ($this->repo->findPatient($q)['id'] ?? 0);
            if ($q === 0 || $q === $p || PatientDistinct::is($p, $q)) {
                continue;
            }
            $a = $this->repo->findPatient($p);
            $b = $this->repo->findPatient($q);
            [$main, $other] = [(int) $a['created_at'], (int) $a['id']] <= [(int) $b['created_at'], (int) $b['id']] ? [$a, $b] : [$b, $a];
            if (!PatientIdentityMatcher::canMergeCards($this->repo->cardsOf((int) $main['id']), $this->repo->cardsOf((int) $other['id']), PatientIdentityMatcher::looseLinked())) {
                $issues->record($r, PatientImportIssueStore::TYPE_BRANCH_MOID_CONFLICT, PatientImportIssueStore::STATUS_MANUAL_REVIEW, $p, $q, null,
                    'Связь в старой МИС: не подтверждена идентичность персон — фамилия, имя, дата рождения и отчество должны совпадать, пол не должен противоречить.');
                $stats['issues']++;

                return;
            }
            try {
                $op = \common\components\patient\PatientMergeWorkflow::request((int) $other['id'], (int) $main['id'], (string) $main['moid'], false, 'archive_link');
                $issues->record($r, PatientImportIssueStore::TYPE_PATIENT_MERGE, PatientImportIssueStore::STATUS_MERGE_PENDING, (int) $main['id'], (int) $other['id'], $op->operationId);
            } catch (\Throwable $e) {
                $issues->record($r, PatientImportIssueStore::TYPE_MERGE_REJECTED, PatientImportIssueStore::STATUS_MANUAL_REVIEW, (int) $main['id'], (int) $other['id'], null, $e->getMessage());
            }
            $stats['issues']++;

            return;
        }
    }

    /** Пациент по MOID: карточка рабочей МИС своего подразделения → patient.moid; объединённый — основной. */
    private function patientFor(string $moid): ?int
    {
        $id = (new Query())->select('patient_id')->from(PatientMisCard::tableName())
            ->where(['branch_id' => $this->ownerBranchId, 'moid' => $moid])->orderBy('id')->scalar();
        if ($id !== false && $id !== null) {
            $p = $this->repo->findPatient((int) $id);

            return $p === null ? null : (int) $p['id'];
        }
        $p = $this->repo->findPatientByMoid($moid);

        return $p === null ? null : (int) $p['id'];
    }
}
