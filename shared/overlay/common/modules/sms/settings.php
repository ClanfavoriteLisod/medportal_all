<?php
// namespace common\modules\sms

declare(strict_types=1);

/**
 * Настройки модуля «SMS» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'sms.enabled' => ['group' => 'sms', 'type' => 'bool', 'default' => false, 'label' => 'SMS-уведомления включены (глобально)', 'projects' => ['clinic'], 'ref' => 'А-18', 'help' => 'Главный выключатель; индивидуальный выключатель пациента — в его карточке. SMS отправляет только клиника (воркер sms-sender). Выключено — SMS не уходят никому.'],
    'sms.mail_account' => ['group' => 'sms', 'type' => 'string', 'default' => '', 'options_from' => 'mail_account', 'label' => 'Почтовый ящик для SMS', 'projects' => ['clinic'], 'ref' => 'А-10', 'help' => 'SMS уходят письмом на шлюз брокера через этот ящик (модуль «Почта»). Пусто — ящик по умолчанию.'],
    'sms.sender' => ['group' => 'sms', 'type' => 'string', 'default' => '', 'label' => 'Адрес отправителя письма для SMS', 'projects' => ['clinic'], 'ref' => 'А-10', 'help' => 'Пусто — адрес выбранного ящика.'],
    'sms.gateway_domain' => ['group' => 'sms', 'type' => 'string', 'default' => '', 'label' => 'Домен email-шлюза SMS-брокера', 'projects' => ['clinic'], 'ref' => 'А-10'],
    'sms.phone_format' => [
        'group' => 'sms',
        'type' => 'enum', 'default' => 'digits', 'label' => 'Вид номера в адресе шлюза брокера', 'projects' => ['clinic'], 'ref' => 'А-10',
        'options' => ['digits' => 'digits — 380501234567@домен', 'plus' => 'plus — +380501234567@домен', 'national' => 'national — 0501234567@домен'],
        'help' => 'Письмо уходит на <номер>@<домен шлюза>; брокеры принимают номер по-разному — см. инструкцию брокера. Проверка: php yii sms/test +380501234567 (на портале).',
    ],
];
