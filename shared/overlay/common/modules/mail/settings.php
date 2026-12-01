<?php
// namespace common\modules\mail

declare(strict_types=1);

/**
 * Настройки модуля «Почта» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'email.enabled' => ['group' => 'email', 'type' => 'bool', 'default' => false, 'label' => 'Email-уведомления пациентам включены (глобально)', 'projects' => ['clinic'], 'help' => 'Главный выключатель; индивидуальный — в карточке пациента (там же адрес). Письма отправляет только клиника (воркер email-sender) через свой SMTP. Выключено — письма не уходят никому.'],
    'email.sender' => ['group' => 'email', 'type' => 'string', 'default' => '', 'label' => 'Адрес отправителя писем пациентам', 'projects' => ['clinic']],
];
