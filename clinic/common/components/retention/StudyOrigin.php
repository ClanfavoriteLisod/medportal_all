<?php

declare(strict_types=1);

namespace common\components\retention;

use common\components\patient\Moid;

/**
 * Происхождение исследования для срока хранения архива (О-5, Син-12): основная клиника, принесено пациентом или исследование филиала.
 * Определяется по Patient ID исследования в PACS: филиал узнаём по приставке MOID (branch.moid_prefix, за ней цифра: BK65432, BK65432a),
 * принесённое пациентом — по хвосту другой клиники (moid.external_suffix, «-P»), остальное — основная клиника.
 * Классификация — чистая функция, база нужна только forStudy().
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
     * @param array<int,string> $branchPrefixes приставки MOID филиалов (не главной клиники): id подразделения => приставка
     * @return array{origin:string,branch_id:?int}
     */
    public static function classify(?string $patId, string $suffix, array $branchPrefixes): array
    {
        $patId = trim((string) $patId);
        $branchId = $patId === '' ? null : Moid::branchOf(Moid::fromPacsId($patId), $branchPrefixes);
        if ($branchId !== null) {
            return ['origin' => self::BRANCH, 'branch_id' => $branchId];
        }
        if ($suffix !== '' && $patId !== '' && str_ends_with($patId, $suffix)) {
            return ['origin' => self::PATIENT, 'branch_id' => null];
        }

        return ['origin' => self::CLINIC, 'branch_id' => null];
    }

    /**
     * Происхождение исследования пациента: Patient ID берётся из решения мед.администратора (pacs_pat_id), приставки филиалов — из базы.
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
        $prefixes = \common\models\Branch::find()->select('moid_prefix')->where(['is_main' => 0])->andWhere(['<>', 'moid_prefix', ''])->indexBy('id')->column();

        return self::classify($patId, Moid::externalSuffix(), $prefixes);
    }
}
