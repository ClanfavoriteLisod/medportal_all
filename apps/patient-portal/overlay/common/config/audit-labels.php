<?php

declare(strict_types=1);

/**
 * Подписи сущностей журнала аудита этого приложения (код => подпись); к подписям основы их добавляет AuditLog::entityLabels().
 */
return [
    'storage_profile' => Yii::t('app', 'Профиль хранилища'),
    'patient_upload' => Yii::t('app', 'Отправка пациента'),
];
