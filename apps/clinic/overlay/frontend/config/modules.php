<?php

declare(strict_types=1);

/** Модули Frontend проекта clinic. Подключается из frontend/config/main.php основы (если файл есть). */
return [
    'medadmin' => ['class' => \frontend\modules\medadmin\Module::class],
    'api' => ['class' => \frontend\modules\api\Module::class],
    'patientapi' => ['class' => \frontend\modules\patientapi\Module::class],
];
