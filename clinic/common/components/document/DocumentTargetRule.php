<?php

declare(strict_types=1);

namespace common\components\document;

use Medportal\Documents\ActionException;
use common\models\Patient;
use common\models\VideoRecord;
use Yii;

/** К чему клиника прикрепляет документ пациента (spec/DOCUMENTS.md, раздел 5): исследование (StudyInstanceUID) или видео этого пациента. */
final class DocumentTargetRule
{
    /** @throws ActionException объект не годится */
    public static function check(Patient $patient, string $target, string $targetId): string
    {
        $ok = match ($target) {
            'study' => preg_match('/^[0-9]+(\.[0-9]+){2,}$/', $targetId) === 1 && strlen($targetId) <= 64,
            'video' => VideoRecord::alive()->andWhere(['id' => (int) $targetId, 'patient_id' => (int) $patient->id])->exists(),
            default => false,
        };
        if (!$ok) {
            throw new ActionException(Yii::t('medadmin', 'Неизвестно, к чему прикреплять.'));
        }

        return $targetId;
    }
}
