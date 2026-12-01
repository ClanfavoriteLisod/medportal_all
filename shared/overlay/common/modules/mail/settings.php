<?php
// namespace common\modules\mail

declare(strict_types=1);

/**
 * Настройки модуля «Почта» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'email.enabled' => ['group' => 'email', 'type' => 'bool', 'default' => false, 'label' => 'Email-уведомления пациентам включены (глобально)', 'projects' => ['clinic'], 'help' => 'Главный выключатель; индивидуальный — в карточке пациента (там же адрес). Письма отправляет только клиника (воркер email-sender) через свой SMTP. Выключено — письма не уходят никому.'],
    'mail.source' => ['group' => 'email', 'type' => 'enum', 'default' => 'file', 'label' => 'Откуда брать настройки почты (SMTP)', 'projects' => ['clinic'], 'options' => ['file' => 'из файла конфигурации сервера (как раньше)', 'db' => 'почтовые ящики на этой странице'], 'help' => 'Ящик по умолчанию становится почтой всего приложения (в том числе писем ядра). Переключайте, когда ящик заведён и «Проверить» прошла успешно.'],
    'email.account' => ['group' => 'email', 'type' => 'string', 'default' => '', 'options_from' => 'mail_account', 'label' => 'Ящик для писем пациентам и сотрудникам', 'projects' => ['clinic'], 'help' => 'Пусто — ящик по умолчанию.'],
    'email.sender' => ['group' => 'email', 'type' => 'string', 'default' => '', 'label' => 'Адрес отправителя писем пациентам', 'projects' => ['clinic'], 'help' => 'Пусто — адрес выбранного ящика.'],
];
