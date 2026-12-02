<?php

declare(strict_types=1);

namespace common\components\retention;

use common\components\pacs\PacsStudyFinder;

/**
 * Происхождение исследования для срока хранения архива (О-5, Син-12): основная клиника, принесено пациентом или исследование филиала.
 * Определяется по Patient ID исследования в PACS: у филиала он «приставка подразделения + номер», у принесённого пациентом — с суффиксом
 * (patient_id.other_clinic_suffix, «-P»), остальное — основная клиника. Классификация — чистая функция, база нужна только forArchive().
 */
final class StudyOrigin
{
    public const CLINIC = 'clinic';
    public const PATIENT = 'patient';
    public const BRANCH = 'branch';

    /** @return array<string,string> */
    public static function labels(): array
    {
        return [self::CLINIC => \Yii::t('medadmin', 'основная клиника'), self::PATIENT => \Yii::t('medadmin', 'принесено пациентом'), self::BRANCH => \Yii::t('medadmin', 'филиал')];
    }

    /**
     * @param array<int,string> $branchBases основы Patient ID карточек пациента в филиалах: id подразделения => приставка + ИД в МИС
     * @return array{origin:string,branch_id:?int}
     */
    public static function classify(?string $patId, string $suffix, array $branchBases): array
    {
        $patId = trim((string) $patId);
        foreach ($branchBases as $branchId => $base) {
            if ($base !== '' && PacsStudyFinder::matchesBase($patId, $base)) {
                return ['origin' => self::BRANCH, 'branch_id' => (int) $branchId];
            }
        }
        if ($suffix !== '' && $patId !== '' && str_ends_with($patId, $suffix)) {
            return ['origin' => self::PATIENT, 'branch_id' => null];
        }

        return ['origin' => self::CLINIC, 'branch_id' => null];
    }

    /**
     * Происхождение исследования пациента: Patient ID берётся из решения мед.администратора (pacs_pat_id), карточки в филиалах — из базы.
     *
     * @return array{origin:string,branch_id:?int}
     */
    public static function forStudy(int $patientId, string $studyIuid): array
    {
        $approval = \common\models\PatientStudyApproval::findOne(['patient_id' => $patientId, 'study_iuid' => $studyIuid]);
        $patId = $approval?->pacs_pat_id;
        if ($patId === null || $patId === '') {
            return ['origin' => self::CLINIC, 'branch_id' => null];
        }
        $branches = \common\models\Branch::find()->where(['is_main' => 0])->indexBy('id')->all();
        $bases = [];
        foreach (\common\models\PatientMisCard::find()->where(['patient_id' => $patientId])->all() as $c) {
            $b = $branches[$c->branch_id] ?? null;
            if ($b !== null && trim((string) $c->mis_moid) !== '') {
                $bases[(int) $c->branch_id] = trim((string) $b->patient_id_prefix) . trim((string) $c->mis_moid);
            }
        }

        return self::classify($patId, (string) \Yii::$app->settings->get('patient_id.other_clinic_suffix'), $bases);
    }
}
