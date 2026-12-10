<?php
// namespace common\config

declare(strict_types=1);

/**
 * Модули основы (platform), есть в любом приложении: система, группы доступа, вход через каталог, почта, хранилища файлов.
 * Приложение может выключить их по умолчанию — common/config/modules-off.php (список id).
 * Модули приложения — в common/config/app-modules.php (если файла нет, работают только эти). Список собирает ModuleRegistry::all().
 */
return [
    \common\modules\system\SystemModule::class,
    \common\modules\access\AccessModule::class,
    \common\modules\ldap\LdapModule::class,
    \common\modules\mail\MailModule::class,
    \common\modules\storage\StorageModule::class,
    \common\modules\netshare\NetshareModule::class,
    \common\modules\menu\MenuModule::class,
    \common\modules\lists\ListsModule::class,
    \common\modules\backup\BackupModule::class,
    \common\modules\update\UpdateModule::class,
];
