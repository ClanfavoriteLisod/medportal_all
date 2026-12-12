<?php

declare(strict_types=1);

namespace common\components\retention;

use common\components\patient\Moid;

/**
 * Происхождение исследования для срока хранения архива (О-5, Син-12): основная клиника или принесено пациентом.
 * У филиалов своих аппаратов нет: исследование под MOID филиала — ошибка отправки (по правилам клиники всё хранится под первичным MOID),
 * оно считается исследованием основной клиники. Принесённое пациентом — хвост после MOID равен суффиксу других клиник подразделения
 * этого MOID (branch.moid_external_suffix: «-P» у главной). BRANCH остаётся только для старых записей архивов.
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
     * @param string[] $moids MOID пациента (первичный и связанные): хвост считается после самого длинного подходящего
     * @return array{origin:string,branch_id:?int}
     */
    public static function classify(?string $patId, array $moids = []): array
    {
        $patId = trim((string) $patId);
        $moid = null;
        foreach ($moids as $m) {
            $m = trim((string) $m);
            if ($m !== '' && Moid::tail($patId, $m) !== null && ($moid === null || strlen($m) > strlen($moid))) {
                $moid = $m;
            }
        }
        $moid ??= Moid::fromPacsId($patId); // MOID пациента не нашёлся — начало Patient ID
        $tail = $moid !== '' ? Moid::tail($patId, $moid) : null;
        if ($tail !== null && Moid::kind($tail, $moid) === Moid::EXTERNAL) {
            return ['origin' => self::PATIENT, 'branch_id' => null];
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
        $moids = \common\models\PatientMisCard::find()->select('moid')->where(['patient_id' => $patientId])->column();
        $moids[] = (string) \common\models\Patient::find()->select('moid')->where(['id' => $patientId])->scalar();

        return self::classify($patId, $moids);
    }
}
