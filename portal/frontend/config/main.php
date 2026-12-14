<?php

declare(strict_types=1);

$params = array_merge(
    require __DIR__ . '/../../common/config/params.php',
    require __DIR__ . '/../../common/config/params-local.php',
    require __DIR__ . '/params.php',
    require __DIR__ . '/params-local.php',
);

// Модули и маршруты приложения: modules.php и url-rules.php рядом (если есть). Главная — правило '' из url-rules.php, иначе site/index.
$modules = is_file(__DIR__ . '/modules.php') ? require __DIR__ . '/modules.php' : [];
$urlRules = is_file(__DIR__ . '/url-rules.php') ? require __DIR__ . '/url-rules.php' : [];
// Контроллеры основы, заменённые приложением (наследником): controller-map.php рядом — маршрут => класс.
$controllerMap = is_file(__DIR__ . '/controller-map.php') ? require __DIR__ . '/controller-map.php' : [];

return [
    'id' => 'app-frontend',
    'basePath' => dirname(__DIR__),
    'bootstrap' => ['log', \common\components\ops\MaintenanceGate::class], // режим обслуживания — 503 (spec/BACKUP-UPDATE.md, 1.3)
    'controllerNamespace' => 'frontend\controllers',
    'controllerMap' => $controllerMap,
    'modules' => $modules,
    'components' => [
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],

        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                ...$urlRules,
                '' => $urlRules[''] ?? 'site/index',
                '<controller:\w+>/<action:\w+>/' => '<controller>/<action>',
            ],
        ],

    ],
    'params' => $params,
];
