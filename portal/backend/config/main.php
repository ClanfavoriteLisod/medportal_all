<?php

$params = array_merge(
    require __DIR__ . '/../../common/config/params.php',
    require __DIR__ . '/../../common/config/params-local.php',
    require __DIR__ . '/params.php',
    require __DIR__ . '/params-local.php'
);

// Контроллеры основы, заменённые приложением (наследником): controller-map.php рядом — маршрут => класс.
$controllerMap = is_file(__DIR__ . '/controller-map.php') ? require __DIR__ . '/controller-map.php' : [];

return [
    'id' => 'app-backend',
    'basePath' => dirname(__DIR__),
    'controllerNamespace' => 'backend\controllers',
    'controllerMap' => $controllerMap,
    'bootstrap' => ['log', \common\components\ops\MaintenanceGate::class], // режим обслуживания — 503 (spec/BACKUP-UPDATE.md, 1.3)
    // Стартовая страница после входа (SiteController::goHome()/goBack()).
    'defaultRoute' => 'dashboard',
    'modules' => [],
    'components' => [
        'errorHandler' => [
            'errorAction' => 'site/error',
        ],

        'urlManager' => [
            'enablePrettyUrl' => true,
            'showScriptName' => false,
            'rules' => [
                '<controller:\w+>/<action:\w+>/' => '<controller>/<action>',
            ],
        ],

    ],
    'params' => $params,
];
