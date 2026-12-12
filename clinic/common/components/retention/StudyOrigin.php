<?php

declare(strict_types=1);

namespace common\components\retention;

use common\components\patient\Moid;

/**
 * Происхождение исследования для срока хранения архива (О-5, Син-12): основная клиника, принесено пациентом или исследование филиала.
 * Определяется по Patient ID исследования в PACS: филиал — по карточке пациента, чей MOID стоит в начале Patient ID (её branch_id;
 * BK65432, BK65432a → карточка BK65432), а если такой карточки нет — по приставке MOID (branch.moid_prefix, за ней цифра); принесённое пациентом — по хвосту другой клиники (moid.external_suffix, «-P»), остальное — основная клиника.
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
     * @param array<int,string> $branchPrefixes приставки MOID филиалов (не главной клиники): id подразделения => приставка — если карточка не нашлась
     * @param array<string,int> $cards карточки пациента: MOID => branch_id подразделения
     * @param int[] $mainBranchIds подразделения главной клиники (их карточки — не филиал)
     * @return array{origin:string,branch_id:?int}
     */
    public static function classify(?string $patId, string $suffix, array $branchPrefixes, array $cards = [], array $mainBranchIds = []): array
    {
        $patId = trim((string) $patId);
        $branchId = null;
        $len = -1;
        foreach ($cards as $moid => $bid) { // карточка, чей MOID стоит в начале Patient ID (самый длинный)
            if (Moid::tail($patId, (string) $moid) !== null && strlen((string) $moid) > $len) {
                [$branchId, $len] = [(int) $bid, strlen((string) $moid)];
            }
        }
        if ($branchId !== null) {
            $branchId = in_array($branchId, array_map('intval', $mainBranchIds), true) ? null : $branchId;
        } elseif ($patId !== '') {
            $branchId = Moid::branchOf(Moid::fromPacsId($patId), $branchPrefixes);
        }
        if ($branchId !== null) {
            return ['origin' => self::BRANCH, 'branch_id' => $branchId];
        }
        if ($suffix !== '' && $patId !== '' && str_ends_with($patId, $suffix)) {
            return ['origin' => self::PATIENT, 'branch_id' => null];
        }

        return ['origin' => self::CLINIC, 'branch_id' => null];
    }

    /**
     * Происхождение исследования пациента: Patient ID берётся из решения мед.администратора (pacs_pat_id), карточки пациента и приставки филиалов — из базы.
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
        $main = \common\models\Branch::find()->select('id')->where(['is_main' => 1])->column();
        $cards = \common\models\PatientMisCard::find()->select(['branch_id', 'moid'])->where(['patient_id' => $patientId])->indexBy('moid')->column();

        return self::classify($patId, Moid::externalSuffix(), $prefixes, $cards, $main);
    }
}
