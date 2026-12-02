<?php

declare(strict_types=1);

/**
 * Боковое меню frontend — разделы основы. Приложение дополняет их в frontend/config/app-menu.php (формат — common\components\web\NavMenu).
 */
return [
    'main' => [
        'title' => Yii::t('app', 'Разделы'),
        'order' => 10,
        'items' => [
            'home' => ['label' => Yii::t('app', 'Главная'), 'route' => 'site/index'],
        ],
    ],
];
