<?php

declare(strict_types=1);

namespace common\components\notify;

use common\components\upload\UploadStatus;
use common\models\PatientDocument;
use common\models\PatientUpload;

/**
 * Прислано самим пациентом: по таким исследованиям и документам SMS и email не отправляются (ни автоматически, ни кнопкой «Уведомить снова») —
 * пациент сам их отправил и ждать от клиники сообщения «на портале новое» незачем.
 */
final class PatientOrigin
{
    /** Исследование пришло из отправки пациента (принято или перенесено; «дубликат» — не в счёт: оно уже было в PACS). */
    public static function study(int $patientId, string $studyUid): bool
    {
        if ($studyUid === '' || preg_match('/^[0-9.]+$/', $studyUid) !== 1) {
            return false;
        }

        return PatientUpload::find()->where(['patient_id' => $patientId, 'kind' => UploadStatus::KIND_STUDY, 'status' => [UploadStatus::ACCEPTED, UploadStatus::DONE]])
            ->andWhere(['like', 'report', '"' . $studyUid . '"'])->exists();
    }

    /** Документ прислан пациентом и принят мед.администратором (по UID документа). */
    public static function document(string $documentUid): bool
    {
        return PatientDocument::find()->where(['uid' => $documentUid, 'source' => 'patient'])->exists();
    }
}
