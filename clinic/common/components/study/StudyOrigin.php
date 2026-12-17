<?php

declare(strict_types=1);

namespace common\components\study;

use common\components\patient\Moid;

/**
 * Происхождение исследования для срока хранения архива (О-5, Син-12): основная клиника, принесено пациентом или исследование филиала.
 * По Patient ID исследования в PACS: хвост после MOID равен суффиксу других клиник подразделения этого MOID (branch.moid_external_suffix,
 * «-P» у главной) — принесено пациентом. Под MOID филиала (BK65432, BK65432a) — по настройке storage.retention_branch_origin: у филиалов
 * нет своих аппаратов, по правилам всё хранится под первичным MOID, поэтому по умолчанию это «принесено пациентом»; можно считать
 * исследованием основной клиники или филиала (тогда — срок филиала). Остальное — основная клиника.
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
     * @param array<string,int> $cards карточки пациента: MOID => branch_id (филиал MOID без карточки — по приставке, {@see Moid::branchIdOf()})
     * @param string $branchAs как считать исследование под MOID филиала: patient | clinic | branch (storage.retention_branch_origin)
     * @return array{origin:string,branch_id:?int}
     */
    public static function classify(?string $patId, array $cards = [], string $branchAs = self::PATIENT): array
    {
        $patId = trim((string) $patId);
        $moid = null;
        $branchId = null;
        foreach ($cards as $m => $bid) { // MOID пациента в начале Patient ID (самый длинный)
            $m = trim((string) $m);
            if ($m !== '' && Moid::tail($patId, $m) !== null && ($moid === null || strlen($m) > strlen($moid))) {
                [$moid, $branchId] = [$m, (int) $bid];
            }
        }
        if ($moid === null) { // MOID пациента не нашёлся — начало Patient ID, подразделение по приставке
            $moid = Moid::fromPacsId($patId);
            $branchId = $moid !== '' ? Moid::branchIdOf($moid) : null;
        }
        $tail = $moid !== '' ? Moid::tail($patId, $moid) : null;
        if ($tail !== null && Moid::kind($tail, $moid) === Moid::EXTERNAL) {
            return ['origin' => self::PATIENT, 'branch_id' => null];
        }
        if ($branchId !== null && !Moid::isMain($branchId)) {
            return match ($branchAs) {
                self::BRANCH => ['origin' => self::BRANCH, 'branch_id' => $branchId],
                self::CLINIC => ['origin' => self::CLINIC, 'branch_id' => null],
                default => ['origin' => self::PATIENT, 'branch_id' => null],
            };
        }

        return ['origin' => self::CLINIC, 'branch_id' => null];
    }

    /**
     * Происхождение исследования пациента: Patient ID берётся из решения мед.администратора (pacs_pat_id), MOID пациента — из базы.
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
        $cards = \common\models\PatientMisCard::find()->select(['branch_id', 'moid'])->where(['patient_id' => $patientId])->andWhere(\common\models\PatientMisCard::current())->indexBy('moid')->column();

        return self::classify($patId, $cards, (string) (\Yii::$app->settings->get('storage.retention_branch_origin') ?: self::PATIENT));
    }
}
