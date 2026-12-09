<?php

declare(strict_types=1);

/**
 * Группы настроек модулей основы (подзаголовки на страницах модулей в backend): id => название.
 * Группы приложения — common/config/app-settings-groups.php (плоский список или вкладки с ключом 'groups'). Собирает SettingController::groups().
 */
return [
    'general' => 'Общие',
    'security' => 'Вход и блокировка',
    'ldap' => 'AD / LDAP: подключение и вход сотрудников',
    'sso' => 'Вход без пароля (Kerberos SSO)',
    'mail' => 'Почта: откуда брать настройки',
    'backup' => 'Резервные копии',
    'update' => 'Обновление',
    'pdf' => 'PDF: создание файлов',
];
