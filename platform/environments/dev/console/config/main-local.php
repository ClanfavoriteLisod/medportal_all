<?php

declare(strict_types=1);

return [
    'bootstrap' => ['gii'],
    'modules' => [
        'gii' => \yii\gii\Module::class,
        'allowedIPs' => ['127.0.0.1', '::1', '192.168.20.*'],
    ],
];
