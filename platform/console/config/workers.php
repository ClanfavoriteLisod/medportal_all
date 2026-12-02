<?php

declare(strict_types=1);

/**
 * Реестр воркеров основы: имя => определение (класс-наследник BaseWorker и, при необходимости, intervalSetting / defaultInterval).
 * Воркеры приложения — console/config/app-workers.php (то же имя заменяет определение основы). Собирает WorkerController::registry().
 * heartbeat — пробный воркер: раз в интервал пишет «жив» в журнал (проверка цепочки systemd → worker/run → журнал).
 */
return [
    'heartbeat' => [
        'class' => \console\workers\HeartbeatWorker::class,
        'defaultInterval' => 30,
    ],
];
