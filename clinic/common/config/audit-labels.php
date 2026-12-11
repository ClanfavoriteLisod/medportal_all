<?php

declare(strict_types=1);

/**
 * Подписи сущностей журнала аудита этого приложения (код => подпись); к подписям основы их добавляет AuditLog::entityLabels().
 */
return [
    'patient_upload' => Yii::t('app', 'Отправка пациента'),
    'staff_branch_id' => Yii::t('app', 'Идентификатор в МИС'),
    'patient' => Yii::t('app', 'Пациент'),
    'branch' => Yii::t('app', 'Подразделение'),
    'pacs_server' => Yii::t('app', 'Подключение к PACS'),
    'patient_study_approval' => Yii::t('app', 'Решение по исследованию'),
    'portal_server' => Yii::t('app', 'Подключение к порталу'),
    'patient_document' => Yii::t('app', 'Документ пациента'),
    'staff_contact' => Yii::t('app', 'Телефон сотрудника для пациентов'),
    'workplace' => Yii::t('app', 'Рабочее место'),
    'video_source' => Yii::t('app', 'Источник видео'),
    'mis_document' => Yii::t('app', 'Документ МИС'),
];
