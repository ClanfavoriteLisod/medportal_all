<?php

declare(strict_types=1);

/** Модули Frontend проекта patient-portal. Подключается из frontend/config/main.php основы (если файл есть). */
return [
    'patient' => ['class' => \frontend\modules\patient\Module::class],
    'share' => ['class' => \frontend\modules\share\Module::class],
    'clinicapi' => ['class' => \Medportal\PortalLink\ClinicApi\Module::class, 'controllerNamespace' => 'frontend\modules\clinicapi\controllers'], // UploadsController — приложение; commands, events, ping — пакет (controllerMap)
];
