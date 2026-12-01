<?php
// namespace common\config

declare(strict_types=1);

/**
 * Модули системы (spec/MODULES.md): порядок — порядок на странице backend «Модули» и в схеме настроек.
 * Новый модуль: класс common\modules\<id>\<Имя>Module (наследник AppModule) и строка здесь.
 */
return [
    \common\modules\system\SystemModule::class,
    \common\modules\access\AccessModule::class,
    \common\modules\patient\PatientModule::class,
    \common\modules\study\StudyModule::class,
    \common\modules\document\DocumentModule::class,
    \common\modules\upload\UploadModule::class,
    \common\modules\cabinet\CabinetModule::class,
    \common\modules\notify\NotifyModule::class,
    \common\modules\staff\StaffModule::class,
    \common\modules\retention\RetentionModule::class,
    \common\modules\live\LiveModule::class,
    \common\modules\api\ApiModule::class,
    \common\modules\pacs\PacsModule::class,
    \common\modules\mis\MisModule::class,
    \common\modules\ldap\LdapModule::class,
    \common\modules\storage\StorageModule::class,
    \common\modules\sms\SmsModule::class,
    \common\modules\mail\MailModule::class,
    \common\modules\portal\PortalModule::class,
];
