<?php
// namespace common\modules\notify

declare(strict_types=1);

/**
 * Настройки модуля «Уведомления пациентам» (формат и поля — как в settings-schema.php).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'notify.mail_account' => ['group' => 'email', 'type' => 'string', 'default' => '', 'options_from' => 'mail_account', 'label' => 'Почтовый ящик для писем', 'projects' => ['clinic'], 'help' => 'Через него уходят письма пациентам (уведомления, буклеты) и письма сотрудникам об уведомлениях. Ящики — модуль «Почта»; пусто — ящик по умолчанию. SMS — свой ящик в модуле SMS.'],
];
