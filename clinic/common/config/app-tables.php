<?php

declare(strict_types=1);

// Таблицы клиники, которые не принадлежат модулю приложения (module/check-tables): [таблица => модуль].
return [
    'worker_state' => 'system', // состояние воркеров (ClinicWorkerHooks, «Воркеры и очереди»)
    'patient_merge_operation' => 'patient_merge',
    'patient_merge_lock' => 'patient_merge',
];
