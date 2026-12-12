<?php

declare(strict_types=1);

namespace common\components\retention;

use common\components\patient\Moid;

/**
 * Происхождение исследования для срока хранения архива (О-5, Син-12): основная клиника, принесено пациентом или исследование филиала.
 * Определяется по Patient ID исследования в PACS: филиал — по карточке пациента, чей MOID стоит в начале Patient ID (её branch_id;
 * BK65432, BK65432a → карточка BK65432), а если такой карточки нет — по приставке MOID (branch.moid_prefix, за ней цифра); принесённое пациентом — по хвосту других клиник подразделения этого MOID (branch.moid_external_suffix: «-P» у главной), остальное — основная клиника.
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
     * @param array<string,int> $cards карточки пациента: MOID => branch_id подразделения (подразделения и их суффиксы — {@see Moid})
     * @return array{origin:string,branch_id:?int}
     */
    public static function classify(?string $patId, array $cards = []): array
    {
        $patId = trim((string) $patId);
        $moid = null;
        $branchId = null;
        foreach ($cards as $m => $bid) { // карточка, чей MOID стоит в начале Patient ID (самый длинный)
            if (Moid::tail($patId, (string) $m) !== null && ($moid === null || strlen((string) $m) > strlen($moid))) {
                [$moid, $branchId] = [(string) $m, (int) $bid];
            }
        }
        if ($moid === null) { // карточки нет — подразделение по приставке
            $moid = Moid::fromPacsId($patId);
            $branchId = $moid !== '' ? Moid::branchIdOf($moid) : null;
        }
        if ($branchId !== null && !Moid::isMain($branchId)) {
            return ['origin' => self::BRANCH, 'branch_id' => $branchId];
        }
        $tail = $moid !== '' ? Moid::tail($patId, $moid) : null;
        if ($tail !== null && Moid::kind($tail, $moid) === Moid::EXTERNAL) {
            return ['origin' => self::PATIENT, 'branch_id' => null];
        }

        return ['origin' => self::CLINIC, 'branch_id' => null];
    }

    /**
     * Происхождение исследования пациента: Patient ID берётся из решения мед.администратора (pacs_pat_id), карточки пациента — из базы.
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
        $cards = \common\models\PatientMisCard::find()->select(['branch_id', 'moid'])->where(['patient_id' => $patientId])->indexBy('moid')->column();

        return self::classify($patId, $cards);
    }
}
