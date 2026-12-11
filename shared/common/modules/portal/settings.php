<?php
// namespace common\modules\portal

declare(strict_types=1);

/**
 * Настройки модуля «Портал пациента» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'queue.poll_interval_sec' => ['group' => 'queue', 'advanced' => true, 'type' => 'int', 'default' => 10, 'label' => 'Интервал опроса очереди команд, секунд (предл.)', 'projects' => ['clinic'], 'ref' => 'Син-4'],
];
