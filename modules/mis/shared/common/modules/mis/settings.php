<?php
// namespace common\modules\mis

declare(strict_types=1);

/**
 * Настройки модуля «МИС» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'patient_api.token' => ['group' => 'mis', 'type' => 'string', 'default' => '', 'label' => 'Ключ доступа к списку и поиску пациентов (/patients.json, /patients/search)', 'projects' => ['clinic'], 'help' => 'Пусто — адреса открыты всем без авторизации (в списке ФИО и даты рождения пациентов). Задан — внешняя программа передаёт его в заголовке X-Api-Key (или Authorization: Bearer …, или параметром key). Длинный случайный ключ, например из 40 символов.'],
    'patient_api.cors_origin' => ['group' => 'mis', 'advanced' => true, 'type' => 'string', 'default' => '', 'label' => 'CORS для API пациентов: с какого сайта разрешены запросы из браузера', 'projects' => ['clinic'], 'help' => 'Пусто — выключено (внешняя программа вне браузера CORS не требует). Для веб-клиента на другом адресе укажите его адрес, например https://crm.example.local, или * (любой; используйте только вместе с ключом patient_api.token).'],
    'mis.import_interval_min' => ['group' => 'mis', 'type' => 'int', 'default' => 15, 'label' => 'Интервал импорта новых карточек из МИС, минут (предл.)', 'projects' => ['clinic'], 'ref' => 'А-19'],
    'mis.import_overlap_sec' => ['group' => 'mis', 'advanced' => true, 'type' => 'int', 'default' => 5000, 'label' => 'Запас назад от водяного знака при импорте из МИС, секунд (как в прежней системе)', 'projects' => ['clinic'], 'ref' => 'А-19'],
    'mis.import_batch' => ['group' => 'mis', 'advanced' => true, 'type' => 'int', 'default' => 500, 'label' => 'Размер страницы при чтении карточек из МИС', 'projects' => ['clinic'], 'ref' => 'А-19'],
    'mis.import_time_budget_sec' => ['group' => 'mis', 'advanced' => true, 'type' => 'int', 'default' => 240, 'label' => 'Предел времени одного запуска импорта, секунд (остаток — в следующий запуск)', 'projects' => ['clinic'], 'ref' => 'А-19'],
    'mis.import_pause_ms' => ['group' => 'mis', 'advanced' => true, 'type' => 'int', 'default' => 300, 'label' => 'Пауза между страницами при чтении МИС, миллисекунд (щадит базу МИС; 0 — без паузы)', 'projects' => ['clinic'], 'ref' => 'А-19'],
    'mis.import_window_start' => ['group' => 'mis', 'type' => 'int', 'default' => 6, 'label' => 'Импорт из МИС работает с часа (0–23; как cron прежней системы)', 'projects' => ['clinic'], 'ref' => 'А-19'],
    'mis.import_window_end' => ['group' => 'mis', 'type' => 'int', 'default' => 21, 'label' => 'Импорт из МИС работает до часа включительно (0–23)', 'projects' => ['clinic'], 'ref' => 'А-19'],
    'mis.count_refresh_min' => ['group' => 'mis', 'advanced' => true, 'type' => 'int', 'default' => 60, 'min' => 1, 'label' => 'Как часто пересчитывать число карточек в МИС, минут (лёгкий запрос COUNT в конце запуска импорта; показывается на странице «Воркеры»)', 'projects' => ['clinic'], 'ref' => 'А-19'],
    'mis.users_sync_hour' => ['group' => 'mis', 'type' => 'int', 'default' => 7, 'label' => 'Справочник пользователей МИС обновляется раз в сутки после часа (0–23; в прежней системе — 07:00)', 'projects' => ['clinic'], 'ref' => 'А-20'],
    'mis.users_exclude' => ['group' => 'mis', 'type' => 'string', 'default' => '', 'label' => 'Логины/ключи пользователей МИС, которые не загружать в справочник (через запятую)', 'projects' => ['clinic'], 'ref' => 'А-20'],
    'mis.doc_header_id' => ['group' => 'mis', 'type' => 'int', 'default' => 0, 'min' => 0, 'label' => 'Документы из МИС: шапка по умолчанию (DocumentHeaderID)', 'projects' => ['clinic'], 'help' => 'Если в документе МИС не указана своя шапка. 0 — без шапки. Шапки — таблица dbo.DocumentHeader Doctor Eleks.'],
    'mis.doc_footer_id' => ['group' => 'mis', 'type' => 'int', 'default' => 0, 'min' => 0, 'label' => 'Документы из МИС: подвал по умолчанию (DocumentFooterID)', 'projects' => ['clinic'], 'help' => 'Если в документе МИС не указан свой подвал. 0 — без подвала. Подвалы — таблица dbo.DocumentFooter Doctor Eleks.'],
];
