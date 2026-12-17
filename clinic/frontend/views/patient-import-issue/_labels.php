<?php
// namespace frontend\views\patient-import-issue

use common\components\mis\PatientImportIssueStore as S;

/** Подписи состояний, причин и решений проблемной карточки МИС: ['status' => [код => [подпись, цвет]], 'type', 'decision', 'operation' => [код => подпись]]. */
return [
    'status' => [
        S::STATUS_MANUAL_REVIEW => [Yii::t('medadmin', 'на проверке'), 'warning'],
        S::STATUS_FAILED => [Yii::t('medadmin', 'ошибка'), 'danger'],
        S::STATUS_PENDING => [Yii::t('medadmin', 'ожидает'), 'secondary'],
        S::STATUS_MERGE_PENDING => [Yii::t('medadmin', 'ждёт объединения'), 'info'],
        S::STATUS_READY => [Yii::t('medadmin', 'в очереди'), 'info'],
        S::STATUS_PROCESSING => [Yii::t('medadmin', 'обрабатывается'), 'primary'],
        S::STATUS_SKIPPED => [Yii::t('medadmin', 'пропущена'), 'secondary'],
        S::STATUS_RESOLVED => [Yii::t('medadmin', 'решено'), 'success'],
    ],
    'type' => [
        S::TYPE_IDENTITY_CONFLICT => Yii::t('medadmin', 'Личность не подтверждена: фамилия, первая буква имени, дата рождения или пол не совпадают с найденной персоной'),
        S::TYPE_BRANCH_MOID_CONFLICT => Yii::t('medadmin', 'Связь в МИС ведёт к другой персоне'),
        S::TYPE_INVALID_PATIENT_DATA => Yii::t('medadmin', 'В карточке МИС не хватает данных'),
        S::TYPE_MERGE_REJECTED => Yii::t('medadmin', 'Объединение персон отклонено'),
        S::TYPE_PATIENT_MERGE => Yii::t('medadmin', 'Объединение персон'),
    ],
    'decision' => [
        S::DECISION_LINK => Yii::t('medadmin', 'привязана к персоне'),
        S::DECISION_SEPARATE => Yii::t('medadmin', 'отдельная персона'),
        S::DECISION_SKIP => Yii::t('medadmin', 'пропущена'),
        S::DECISION_RETRY => Yii::t('medadmin', 'повторить'),
    ],
    'operation' => [
        'requested' => Yii::t('medadmin', 'запрошено, ждёт портал'),
        'portal_prepared' => Yii::t('medadmin', 'портал готов'),
        'clinic_applied' => Yii::t('medadmin', 'применено в клинике, ждёт портал'),
        'portal_applied' => Yii::t('medadmin', 'применено на портале'),
        'completed' => Yii::t('medadmin', 'завершено'),
        'rejected' => Yii::t('medadmin', 'отклонено'),
        'failed_retry' => Yii::t('medadmin', 'сбой, будет повтор'),
    ],
];
