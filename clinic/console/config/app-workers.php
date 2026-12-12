<?php

declare(strict_types=1);

/**
 * Реестр воркеров клиники (Н-9): имя => конфигурация; дополняет console/config/workers.php основы (heartbeat здесь — со своим интервалом). Запуск: php yii worker/run <имя>.
 * Планируемые воркеры по плану разработки (раздел 7), добавляются по мере этапов:
 *   portal-sender   передача команд на портал по порядку (Син-4)  — ЕСТЬ
 *   notification-sender  отправка SMS (email-шлюз брокера, А-10) и писем (SMTP клиники) пациентам — ЕСТЬ
 *   mis-import      импорт карточек и (раз в сутки) справочника пользователей МИС всех активных подразделений (А-19, А-20) — ЕСТЬ
 *   pacs-download   скачивание из PACS параллельно, по приёмникам (И-5, И-12, И-13) — ЕСТЬ
 *   pacs-compress   сжатие скачанных снимков без потерь — ЕСТЬ
 *   pacs-prepare    DICOMDIR, кадры браузерного просмотрщика (JPEG) — ЕСТЬ
 *   archive-builder защищённый ZIP с паролем (Ар-1…Ар-4)         — ЕСТЬ; выгрузка в S3 (О-2) — archive-upload, ЕСТЬ
 *   retention       политика хранения (Син-12)                  — ЕСТЬ
 *   upload-intake   забор отправок пациентов с портала, проверка файлов (zip-бомбы, DICOM, дубли), состояния порталу (Син-5, Б-10, А-15) — ЕСТЬ
 *   live-hub        хаб живых событий (SSE): ход подготовки исследований без постоянных запросов браузера — ЕСТЬ
 *   portal-fetch    забор событий портала: скачивания, заявки «Підготувати образ» (Син-13) — ЕСТЬ
 */
return [
    'mis-import' => [
        'class' => \console\workers\MisImportWorker::class,
    ],
    'pacs-download' => [
        'class' => \console\workers\PacsDownloadWorker::class,
    ],
    'pacs-compress' => [
        'class' => \console\workers\PacsCompressWorker::class,
    ],
    'pacs-prepare' => [
        'class' => \console\workers\PacsPrepareWorker::class,
    ],
    'archive-builder' => [
        'class' => \console\workers\ArchiveBuilderWorker::class,
    ],
    'archive-upload' => [
        'class' => \console\workers\ArchiveUploadWorker::class,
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
    'video-copy' => [
        'class' => \console\workers\VideoCopyWorker::class,
    ],
    'video-prepare' => [
        'class' => \console\workers\VideoPrepareWorker::class,
    ],
    'video-upload' => [
        'class' => \console\workers\VideoUploadWorker::class,
    ],
    'study-export' => [
        'class' => \console\workers\StudyExportWorker::class,
    ],
    'misdoc-sync' => [
        'class' => \console\workers\MisdocSyncWorker::class,
        'intervalSetting' => 'misdoc.interval',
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
