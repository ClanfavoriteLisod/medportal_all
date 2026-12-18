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
    \Medportal\Common\Patient\Module::class,
    \Medportal\Common\Study\Module::class,
    \Medportal\Common\Video\Module::class,
    \Medportal\Common\StudyExport\Module::class,
    \Medportal\Common\StudyHold\Module::class,
    \Medportal\Common\Cabinet\Module::class,
    \Medportal\Common\Handout\Module::class,
    \Medportal\Common\Guide\Module::class,
    \Medportal\Common\Notify\Module::class,
    \Medportal\Common\Staff\Module::class,
    \Medportal\Common\Retention\Module::class,
    \Medportal\Common\Live\Module::class,
    \Medportal\Common\Pacs\Module::class,
    \Medportal\Common\Mis\Module::class,
    \Medportal\Common\Portal\Module::class,
];
