<?php

declare(strict_types=1);

/**
 * Контроллеры основы, которые клиника заменяет своими (наследниками): маршрут => класс. Подключает frontend/config/main.php.
 */
return [
    'site' => \frontend\controllers\ClinicSiteController::class,
];
