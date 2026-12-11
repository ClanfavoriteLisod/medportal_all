<?php
// namespace common\modules\notify

declare(strict_types=1);

/**
 * Настройки модуля «Уведомления пациентам» (формат и поля — как в settings-schema.php).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'email.enabled' => ['group' => 'email', 'type' => 'bool', 'default' => false, 'label' => 'Email-уведомления пациентам включены (глобально)', 'projects' => ['clinic'], 'help' => 'Главный выключатель; индивидуальный — в карточке пациента (там же адрес). Письма отправляет только клиника (воркер email-sender) через свой SMTP. Выключено — письма не уходят никому.'],
    'notify.mail_account' => ['group' => 'email', 'type' => 'string', 'default' => '', 'options_from' => 'mail_account', 'label' => 'Почтовый ящик для писем', 'projects' => ['clinic'], 'help' => 'Через него уходят письма пациентам (уведомления, буклеты) и письма сотрудникам об уведомлениях. Ящики — модуль «Почта»; пусто — ящик по умолчанию. SMS — свой ящик в модуле SMS.'],
    'email.sender' => ['group' => 'email', 'type' => 'string', 'default' => '', 'label' => 'Адрес отправителя писем пациентам', 'projects' => ['clinic'], 'help' => 'Пусто — адрес выбранного ящика.'],
    'notify.window_from' => [
        'group' => 'notify_time', 'type' => 'string', 'default' => '', 'pattern' => '/^([01]?\d|2[0-3]):[0-5]\d$/', 'patternHint' => 'Время ЧЧ:ММ, например 09:00.',
        'label' => 'Уведомлять пациентов с', 'projects' => ['clinic'],
        'help' => 'ЧЧ:ММ. Вне окна SMS и письма ждут в очереди и уходят, когда оно откроется. Пусто (здесь или в «до») — в любое время. Окно может переходить через полночь.',
    ],
    'notify.window_to' => [
        'group' => 'notify_time', 'type' => 'string', 'default' => '', 'pattern' => '/^([01]?\d|2[0-3]):[0-5]\d$/', 'patternHint' => 'Время ЧЧ:ММ, например 21:00.',
        'label' => 'Уведомлять пациентов до', 'projects' => ['clinic'], 'help' => 'ЧЧ:ММ, не включительно (21:00 — последнее сообщение уходит в 20:59).',
    ],
    'notify.window_channels' => [
        'group' => 'notify_time', 'type' => 'enum', 'default' => 'both', 'label' => 'Окно действует для', 'projects' => ['clinic'],
        'options' => ['both' => 'SMS и писем', 'sms' => 'только SMS (письма — в любое время)'],
    ],
];
