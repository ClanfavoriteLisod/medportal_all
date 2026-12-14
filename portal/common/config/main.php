<?php

declare(strict_types=1);

// Общий конфиг — от основы (medportal/core: config/main-common.php: язык, кеши, RBAC, тема видов, словарь app),
// дополнения приложения — project.php рядом (bootstrap, components, свои словари).
return (require dirname(__DIR__, 2) . '/vendor/medportal/core/config/main-common.php')(dirname(__DIR__, 2), require __DIR__ . '/project.php');
