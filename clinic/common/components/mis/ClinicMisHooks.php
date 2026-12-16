<?php

declare(strict_types=1);

namespace common\components\mis;

use Medportal\Mis\HooksInterface;
use common\models\Branch;
use common\models\MisUser;
use common\models\Patient;
use common\models\PatientMisCard;

/** Крючки клиники для документной части пакета mis (параметр `mis.hooks`, spec/MIS-DOCS.md): подразделения с МИС, подключение, карточки, сотрудники МИС. */
final class ClinicMisHooks implements HooksInterface
{
    public function branches(): array
    {
        $out = [];
        foreach (Branch::find()->where(['active' => 1])->orderBy(['id' => SORT_ASC])->all() as $b) {
            if ($b->hasMisSource()) {
                $out[(int) $b->id] = ['name' => (string) $b->name, 'mis_type' => (string) $b->mis_type];
            }
        }

        return $out;
    }

    public function query(int $branchId): callable
    {
        $b = Branch::findOne($branchId) ?? throw new \RuntimeException('Подразделение не найдено.');

        return (new MisImportService())->queryFor($b);
    }

    public function userNames(int $branchId): array
    {
        $out = [];
        foreach (MisUser::find()->where(['branch_id' => $branchId])->orderBy(['active' => SORT_DESC])->all() as $u) {
            foreach ([$u->mis_id, $u->login, $u->mis_ref] as $k) {
                $k = mb_strtolower(trim((string) $k));
                if ($k !== '') {
                    $out[$k] ??= (string) $u->full_name;
                    if (($pos = strrpos($k, '\\')) !== false) { // DOMAIN\login
                        $out[substr($k, $pos + 1)] ??= (string) $u->full_name;
                    }
                }
            }
        }

        return $out;
    }

    public function patientId(int $branchId, string $misPatient): ?int
    {
        $card = PatientMisCard::find()->where(['branch_id' => $branchId, 'mis_pt_id' => $misPatient])->one();
        $p = $card !== null ? Patient::findOne((int) $card->patient_id) : null;
        while ($p !== null && $p->merged_into_id !== null) {
            $p = Patient::findOne((int) $p->merged_into_id);
        }

        return $p !== null ? (int) $p->id : null;
    }

    public function cards(int $patientId): array
    {
        $out = [];
        foreach (PatientMisCard::find()->where(['patient_id' => $patientId])->all() as $c) {
            $out[] = [(int) $c->branch_id, (string) $c->mis_pt_id, (string) $c->moid];
        }

        return $out;
    }

    public function hasCabinet(int $patientId): bool
    {
        $p = Patient::findOne($patientId);

        return $p !== null && $p->cabinet !== null && $p->cabinet->isActive() && \common\components\cabinet\CabinetAuto::blockedState($p) === null;
    }

    public function patientMoid(int $patientId): string
    {
        return \common\components\patient\PatientMoid::of($patientId);
    }

    public function patientName(int $patientId): string
    {
        return (string) (Patient::findOne($patientId)?->fullname ?? '');
    }
}
