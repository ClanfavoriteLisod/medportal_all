<?php

declare(strict_types=1);

/** Модули Frontend проекта patient-portal. Подключается из frontend/config/main.php (его правит tools/patch-project.php). */
return [
    'patient' => ['class' => \frontend\modules\patient\Module::class],
    'share' => ['class' => \frontend\modules\share\Module::class],
    'clinicapi' => ['class' => \frontend\modules\clinicapi\Module::class],
];
