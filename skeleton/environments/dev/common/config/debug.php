<?php

declare(strict_types=1);
if (YII_ENV_DEV) {
    $config = [
        'bootstrap' => ['gii', 'debug'],
        'modules' => [
            'debug' => [
                'class' => \yii\debug\Module::class,
                'allowedIPs' => ['127.0.0.1', '::1', '192.168.20.*'],
            ],
            'gii' => [
                'class' => \yii\gii\Module::class,
                'allowedIPs' => ['127.0.0.1', '::1', '192.168.20.*'],
            ]
        ]

    ];
    return $config;
}

return [];
