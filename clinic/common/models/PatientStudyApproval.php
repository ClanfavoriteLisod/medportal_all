<?php

namespace common\models;

use Medportal\Core\Audit\AuditLogBehavior;
use yii\db\ActiveRecord;

/**
 * Решение мед.администратора по исследованию пациента из PACS (исследование целиком).
 *
 * @property int $id
 * @property int $patient_id
 * @property string $study_iuid
 * @property string $decision approved | hidden
 * @property string|null $study_datetime
 * @property string|null $modality
 * @property string|null $description
 * @property string|null $pacs_pat_id
 * @property int $decided_by
 * @property int $decided_at
 */
class PatientStudyApproval extends ActiveRecord
{
    public const APPROVED = 'approved';
    public const HIDDEN = 'hidden';

    public static function tableName()
    {
        return '{{%patient_study_approval}}';
    }

    public function behaviors()
    {
        return [['class' => AuditLogBehavior::class, 'entity' => 'patient_study_approval']];
    }

    /** @return array<string,self> решения по пациенту, по study_iuid */
    public static function forPatient(int $patientId): array
    {
        $out = [];
        foreach (static::find()->where(['patient_id' => $patientId])->all() as $a) {
            $out[$a->study_iuid] = $a;
        }

        return $out;
    }
}
