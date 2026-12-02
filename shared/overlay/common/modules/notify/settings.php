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
];
