<?php
// namespace common\modules\live

declare(strict_types=1);

/**
 * Настройки модуля «Живые обновления» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'live.port' => ['group' => 'general', 'advanced' => true, 'type' => 'int', 'default' => 8765, 'min' => 1024, 'max' => 65535, 'label' => 'Порт хаба живых событий (127.0.0.1)', 'projects' => ['clinic'], 'help' => 'Хаб слушает только локальный адрес; наружу его отдаёт Apache. Порт должен совпадать с ProxyPass в настройках Apache.'],
];
