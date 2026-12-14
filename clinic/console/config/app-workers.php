<?php

declare(strict_types=1);

/**
 * Реестр воркеров клиники (Н-9): имя => конфигурация; дополняет console/config/workers.php основы (heartbeat здесь — со своим интервалом). Запуск: php yii worker/run <имя>.
 * Планируемые воркеры по плану разработки (раздел 7), добавляются по мере этапов:
 *   portal-sender   передача команд на портал по порядку (Син-4)  — ЕСТЬ
 *   notification-sender  отправка SMS (email-шлюз брокера, А-10) и писем (SMTP клиники) пациентам — ЕСТЬ
 *   mis-import      импорт карточек и (раз в сутки) справочника пользователей МИС всех активных подразделений (А-19, А-20) — ЕСТЬ
 *   task-<очередь>  шаги задач обработки (пакет medportal/tasks, spec/TASKS.md): скачивание из PACS, сжатие, подготовка, упаковка, хранилище,
 *                   FTP, видео — воркеры появляются сами по зарегистрированным видам шагов (прежние pacs-*, archive-*, video-copy/prepare убраны 2026-12-13)
 *   retention       политика хранения (Син-12)                  — ЕСТЬ
 *   upload-intake   забор отправок пациентов с портала, проверка файлов (zip-бомбы, DICOM, дубли), состояния порталу (Син-5, Б-10, А-15) — ЕСТЬ
 *   live-hub        хаб живых событий (SSE): ход подготовки исследований без постоянных запросов браузера — ЕСТЬ
 *   study-hold-sheet  таблица врачей Google Sheets → разрешения на выдачу (модуль study_hold; читает только при ждущих задачах) — ЕСТЬ
 *   portal-fetch    забор событий портала: скачивания, заявки «Підготувати образ» (Син-13) — ЕСТЬ
 */
return [
    'mis-import' => [
        'class' => \console\workers\MisImportWorker::class,
    ],
    'live-hub' => [
        'class' => \console\workers\LiveHubWorker::class,
    ],
    'portal-sender' => [
        'class' => \console\workers\PortalSenderWorker::class,
    ],
    'notification-sender' => [
        'class' => \console\workers\NotificationSenderWorker::class,
    ],
    'upload-intake' => [
        'class' => \console\workers\UploadIntakeWorker::class,
        'intervalSetting' => 'upload.poll_interval_sec',
    ],
    'retention' => [
        'class' => \console\workers\RetentionWorker::class,
    ],
    'portal-fetch' => [
        'class' => \console\workers\PortalFetchWorker::class,
        'intervalSetting' => 'queue.poll_interval_sec',
    ],
    'misdoc-sync' => [
        'class' => \console\workers\MisdocSyncWorker::class,
        'intervalSetting' => 'misdoc.interval',
    ],
    'study-hold-sheet' => [
        'class' => \console\workers\StudyHoldSheetWorker::class,
        'intervalSetting' => 'study_hold.poll_sec',
    ],
    'staff-notifier' => [
        'class' => \console\workers\StaffNotifierWorker::class,
    ],
    'system-monitor' => [
        'class' => \console\workers\SystemMonitorWorker::class,
    ],
    'heartbeat' => [
        'class' => \console\workers\HeartbeatWorker::class,
        'intervalSetting' => 'queue.poll_interval_sec',
    ],
];
