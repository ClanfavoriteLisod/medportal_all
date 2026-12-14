<?php

declare(strict_types=1);

/** Модули Frontend проекта clinic. Подключается из frontend/config/main.php основы (если файл есть). */
return [
    'patientapi' => ['class' => \frontend\modules\patientapi\Module::class],
];
