<?php

declare(strict_types=1);

/**
 * Контроллеры основы, которые клиника заменяет своими (наследниками): маршрут => класс. Подключает backend/config/main.php.
 */
return [
    'dashboard' => \backend\controllers\ClinicDashboardController::class,
];
