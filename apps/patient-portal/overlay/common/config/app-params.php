<?php

declare(strict_types=1);

// Параметры портала поверх common/config/params.php основы.
return [
    // приложение для модулей (таблицы, права, экраны — AppModule::bySide)
    'app.side' => 'portal',
    // модуль «Обновление»: релизы GitHub Actions этого репозитория, набор портала
    'update.repo' => 'ClanfavoriteLisod/medportal_all',
    'update.set' => 'patient-portal-install',
];
