<?php

declare(strict_types=1);

/**
 * Боковое меню backend — разделы основы. Приложение дополняет их в backend/config/app-menu.php (формат — common\components\web\NavMenu).
 */
return [
    'panel' => [
        'title' => Yii::t('app', 'Панель'),
        'order' => 10,
        'items' => [
            'dashboard' => ['label' => Yii::t('app', 'Дашборд'), 'route' => 'dashboard/index'],
        ],
    ],
    'system' => [
        'title' => Yii::t('app', 'Система'),
        'order' => 20,
        'items' => [
            'setting' => ['label' => Yii::t('app', 'Настройки системы'), 'route' => 'setting/index'],
            'module' => ['label' => Yii::t('app', 'Модули'), 'route' => 'module/index'],
            'access-group' => ['label' => Yii::t('app', 'Группы доступа'), 'route' => 'access-group/index'],
            'user-access' => ['label' => Yii::t('app', 'Права пользователей'), 'route' => 'user-access/index'],
            'storage' => ['label' => Yii::t('app', 'Хранилища'), 'route' => 'storage/index'],
            'backup' => ['label' => Yii::t('app', 'Резервные копии'), 'route' => 'backup/index'],
            'update' => ['label' => Yii::t('app', 'Обновление'), 'route' => 'update/index'],
            'ops' => ['label' => Yii::t('app', 'Задания'), 'route' => 'ops/index'],
        ],
    ],
    'admin' => [
        'title' => Yii::t('app', 'Администрирование'),
        'order' => 90,
        'items' => [
            'user' => ['label' => Yii::t('app', 'Пользователи'), 'route' => 'user/index'],
            'role' => ['label' => Yii::t('app', 'Роли'), 'route' => 'role/index'],
            'permission' => ['label' => Yii::t('app', 'Права'), 'route' => 'permission/index'],
            'audit-log' => ['label' => Yii::t('app', 'Журнал аудита'), 'route' => 'audit-log/index'],
        ],
    ],
];
