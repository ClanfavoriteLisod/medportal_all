<?php

declare(strict_types=1);

/**
 * Меню backend клиники поверх backend/config/menu.php основы (формат — common\components\web\NavMenu).
 */
return [
    'system' => [
        'items' => [
            'branding' => ['label' => Yii::t('app', 'Оформление портала'), 'route' => 'branding/index', 'before' => 'storage'],
        ],
    ],
    'clinic' => [
        'title' => Yii::t('app', 'Клиника'),
        'order' => 30,
        'items' => [
            'branch' => ['label' => Yii::t('app', 'Подразделения'), 'route' => 'branch/index'],
            'mis-user' => ['label' => Yii::t('app', 'Пользователи МИС'), 'route' => 'mis-user/index'],
            'staff-identifier' => ['label' => Yii::t('app', 'Идентификаторы в МИС'), 'route' => 'staff-identifier/index'],
            'medadmin-personal' => ['label' => Yii::t('app', 'Личные мед.администраторы'), 'route' => 'medadmin-personal/index'],
        ],
    ],
    'integrations' => [
        'title' => Yii::t('app', 'Интеграции'),
        'order' => 40,
        'items' => [
            'pacs' => ['label' => Yii::t('app', 'PACS'), 'route' => 'pacs/index'],
            'portal' => ['label' => Yii::t('app', 'Портал пациента'), 'route' => 'portal/index'],
            'misdoc' => ['label' => Yii::t('app', 'Документы из МИС'), 'route' => 'misdoc/index', 'module' => 'misdoc'],
            'study-hold-sheet' => ['label' => Yii::t('app', 'Таблица врачей (Google)'), 'route' => 'study-hold-sheet/index', 'module' => 'study_hold'],
        ],
    ],
    'monitoring' => [
        'title' => Yii::t('app', 'Мониторинг'),
        'order' => 50,
        'items' => [
            'worker-status' => ['label' => Yii::t('app', 'Воркеры и очереди'), 'route' => 'worker-status/index'],
            'staff-notice' => [
                'label' => static function (): string {
                    $n = \common\models\StaffNotification::unreadCount((int) Yii::$app->user->id);

                    return Yii::t('app', 'Уведомления') . ($n > 0 ? ' (' . $n . ')' : '');
                },
                'route' => 'staff-notice/index',
            ],
        ],
    ],
];
