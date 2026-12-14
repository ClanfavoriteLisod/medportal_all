<?php
// namespace common\config

declare(strict_types=1);

/**
 * Модули приложения (spec/MODULES.md) — после модулей основы (medportal/core: common/config/modules.php) и пакетов medportal (их medportal.php).
 * Классы модулей — пакет medportal/common (общие с порталом); части модулей, которые знают классы клиники, — app-module-parts.php клиники.
 * Порядок — порядок на странице backend «Модули» и в схеме настроек.
 * Новый модуль: класс common\modules\<id>\<Имя>Module (наследник AppModule) и строка здесь.
 */
return [
    \common\modules\patient\PatientModule::class,
    \common\modules\study\StudyModule::class,
    \common\modules\document\DocumentModule::class,
    \common\modules\video\VideoModule::class,
    \common\modules\study_export\StudyExportModule::class,
    \common\modules\study_hold\StudyHoldModule::class,
    \common\modules\upload\UploadModule::class,
    \common\modules\cabinet\CabinetModule::class,
    \common\modules\handout\HandoutModule::class,
    \common\modules\guide\GuideModule::class,
    \common\modules\notify\NotifyModule::class,
    \common\modules\staff\StaffModule::class,
    \common\modules\retention\RetentionModule::class,
    \common\modules\live\LiveModule::class,
    \common\modules\pacs\PacsModule::class,
    \common\modules\mis\MisModule::class,
    \common\modules\misdoc\MisdocModule::class,
    \common\modules\portal\PortalModule::class,
];
