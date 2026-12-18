<?php

declare(strict_types=1);

namespace common\components\mis;

use common\models\PatientMisCard;
use yii\db\Query;

/**
 * Импорт архивной МИС подразделения — только связь по MOID (spec/MIS-ARCHIVE.md, решения 2–3). Тот же интерфейс, что PatientImporter::import(),
 * им пользуется MisImportService для подразделения с archive_of.
 *
 * Карточка старой МИС привязывается к нашему пациенту с тем же MOID: сначала по карточке рабочей МИС своего подразделения с этим MOID,
 * затем по patient.moid; объединённый — к основному. Нет у нас — пропуск (пациент не создаётся). Карточка сохраняется целиком
 * (как карточка подразделения), без связи branch_moid (связь старой МИС — в archive_link, только показ: на объединение не влияет);
 * профиль, ответственные, почта и первичный MOID не пересчитываются.
 * Итог: processed — прочитано, updated — связано, skipped — нет у нас.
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
    public function import(array $records): array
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
                        'branch_moid' => null,
                        'archive_link' => $r->branchMoid !== null && trim((string) $r->branchMoid) !== '' ? mb_substr(trim((string) $r->branchMoid), 0, 64) : null, // связь в старой МИС — только показ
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
                }
                $stats['processed']++;
            } catch (\Throwable $e) {
                $stats['errors'][] = "{$r->branchId}/{$r->misPtId} ({$r->misMoid}): " . $e->getMessage();
            }
        }

        return $stats;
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
