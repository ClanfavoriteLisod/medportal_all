<?php
// namespace common\modules\ldap

declare(strict_types=1);

/**
 * Настройки модуля «AD / LDAP» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'ldap.mail_attribute' => ['group' => 'security', 'type' => 'string', 'default' => 'mail', 'label' => 'Атрибут LDAP с почтой сотрудника', 'projects' => ['clinic'], 'help' => 'Откуда берётся почта для уведомлений: при входе, в ldap-sync/import и раз в сутки воркером staff-notifier. В Active Directory это mail.'],
];
