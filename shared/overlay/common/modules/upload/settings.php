<?php
// namespace common\modules\upload

declare(strict_types=1);

/**
 * Настройки модуля «Отправки от пациентов» (формат и поля — как в settings-schema.php; ключи прежние, значения в БД не переносились).
 * Схему всех настроек собирает ModuleRegistry::settingsSchema().
 */
return [
    'buffer.retention_days' => ['group' => 'storage', 'type' => 'int', 'default' => 0, 'label' => 'Срок хранения файлов пациента в буфере, дней (0 — бессрочно)', 'projects' => ['clinic'], 'ref' => 'Син-5'],
    'buffer.keep_days' => ['group' => 'storage', 'type' => 'int', 'default' => 14, 'min' => 0, 'max' => 3650, 'label' => 'Сколько хранить файл в буфере после решения (принято, перенесено, отклонено), дней (0 — бессрочно)', 'projects' => ['clinic'], 'ref' => 'Син-5', 'help' => 'После решения мед.администратора срок хранения файла в буфере считается от этого дня заново: за это время файл можно скачать повторно. Запись об отправке остаётся в списке как история, файл из буфера убирает воркер по истечении срока.'],
    'upload.enabled' => ['group' => 'uploads', 'type' => 'bool', 'default' => false, 'label' => 'Приём исследований и документов от пациентов включён', 'projects' => ['clinic', 'portal'], 'ref' => 'П-12', 'help' => "Включает на портале раздел «Отправить своё». Нужно хранилище в назначении «Буфер отправок пациентов» и ключ портала в «Портал: запись в буфер» (backend → Хранилища → Назначения) и воркер upload-intake в клинике."],
    'upload.queue_claim_minutes' => ['group' => 'uploads', 'advanced' => true, 'type' => 'int', 'default' => 120, 'min' => 5, 'max' => 1440, 'label' => 'Очередь для программы загрузки в PACS: на сколько минут исследование закрепляется за программой после «взять в работу»', 'projects' => ['clinic'], 'help' => 'Если программа взяла исследование и не сообщила результат за это время, оно снова появляется в очереди. Доступ к очереди — ключ patient_api.token (он обязателен).'],
    'upload.max_size_gb' => ['group' => 'uploads', 'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 5, 'label' => 'Максимальный размер ZIP с исследованием, ГБ', 'projects' => ['portal'], 'ref' => 'П-12'],
    'upload.per_day' => ['group' => 'uploads', 'type' => 'int', 'default' => 5, 'min' => 1, 'max' => 100, 'label' => 'Сколько отправок пациент может сделать за сутки', 'projects' => ['clinic', 'portal'], 'ref' => 'П-12'],
    'upload.pending_max' => ['group' => 'uploads', 'type' => 'int', 'default' => 3, 'min' => 1, 'max' => 50, 'label' => 'Сколько нерассмотренных отправок может быть у пациента одновременно', 'projects' => ['clinic', 'portal'], 'ref' => 'П-12'],
    'upload.url_ttl_min' => ['group' => 'uploads', 'advanced' => true, 'type' => 'int', 'default' => 120, 'min' => 10, 'max' => 1440, 'label' => 'На сколько минут выдаётся форма загрузки (файл нужно успеть передать)', 'projects' => ['portal'], 'ref' => 'П-12'],
    'upload.part_size_mb' => ['group' => 'uploads', 'advanced' => true, 'type' => 'int', 'default' => 32, 'min' => 5, 'max' => 512, 'label' => 'Размер части при загрузке большого ZIP пациентом (докачка при обрыве), МБ', 'projects' => ['portal'], 'ref' => 'П-12', 'help' => 'Файл больше этого размера грузится по частям: при обрыве связи уже загруженные части сохраняются, и пациент продолжает с места обрыва. Для файлов меньше этого размера докачка не нужна. Нужен ключ портала с правами PutObject, AbortMultipartUpload и ListMultipartUploadParts на бакет «буфер» и CORS с методом PUT (docs/AWS-S3.md).'],
    'upload.resume_hours' => ['group' => 'uploads', 'advanced' => true, 'type' => 'int', 'default' => 24, 'min' => 1, 'max' => 168, 'label' => 'Сколько часов можно продолжить недогруженный файл', 'projects' => ['portal'], 'ref' => 'П-12', 'help' => 'После этого срока недогруженная отправка закрывается, а загруженные части удаляются из хранилища.'],
    'upload.doc_max_mb' => ['group' => 'uploads', 'type' => 'int', 'default' => 20, 'min' => 1, 'max' => 100, 'label' => 'Максимальный размер документа от пациента, МБ', 'projects' => ['clinic', 'portal'], 'ref' => 'П-12'],
    'upload.doc_max_pages' => ['group' => 'intake', 'type' => 'int', 'default' => 30, 'min' => 1, 'max' => 200, 'label' => 'Максимум страниц в PDF от пациента', 'projects' => ['clinic'], 'ref' => 'П-12'],
    'upload.doc_mode' => [
        'group' => 'intake',
        'type' => 'enum', 'default' => 'as_is', 'label' => 'Как принимать документы пациента', 'projects' => ['clinic'], 'ref' => 'П-12',
        'options' => ['as_is' => 'как есть (PDF, JPEG, PNG после проверки)', 'normalize' => 'привести к PDF (сжатие, поворот, без метаданных; нужны ImageMagick и poppler-utils)'],
        'help' => "Режим «привести к PDF»: фото уменьшается до A4/200 dpi, снимаются EXIF и GPS, бесцветные страницы — в оттенки серого; PDF перерисовывается постранично (скрипты и вложения не переносятся, текстовый слой теряется). Обрезка фона и выравнивание перспективы не выполняются.",
    ],
    'upload.doc_accept_mode' => [
        'group' => 'intake', 'type' => 'enum', 'default' => 'documents', 'label' => 'Что делать, когда мед.администратор принимает документ от пациента', 'projects' => ['clinic'], 'ref' => 'П-12',
        'options' => ['documents' => 'добавить в документы пациента (с пометкой «от пациента») и показать на портале', 'manual' => 'только принять: администратор сам переносит файл (в МИС) и нажимает «Перенесено»'],
        'help' => "Касается только документов; исследования (ZIP) всегда переносятся вручную в PACS. При первом варианте файл из буфера удаляется сразу после добавления; публикация на портале — по document.publish_on_upload.",
    ],
    'upload.doc_retention' => [
        'group' => 'intake', 'type' => 'enum', 'default' => 'same', 'label' => 'Срок хранения документов, присланных пациентом (копия в облаке)', 'projects' => ['clinic'], 'ref' => 'Син-12',
        'options' => ['same' => 'как у остальных документов (storage.retention_days)', 'days' => 'свой срок, дней (ниже)', 'unlimited' => 'бессрочно'],
        'help' => 'Действует на документы, добавленные из принятых отправок пациента; у уже добавленных срок можно изменить вручную в «Сроки хранения».',
    ],
    'upload.doc_retention_days' => ['group' => 'intake', 'type' => 'int', 'default' => 365, 'min' => 1, 'max' => 36500, 'label' => 'Свой срок хранения документов пациента, дней (при варианте «свой срок»)', 'projects' => ['clinic'], 'ref' => 'Син-12'],
    'upload.doc_expiry_policy' => [
        'group' => 'intake', 'type' => 'enum', 'default' => 'same', 'label' => 'Что делать с документом, присланным пациентом, когда срок хранения истёк', 'projects' => ['clinic'], 'ref' => 'Син-12',
        'options' => ['same' => 'как у остальных документов (document.expiry_policy)', '1' => 'удалить копию из облака', '2' => 'скрыть от пациента и позже удалить копию', '3' => 'продлить, если пациент не открывал (иначе удалить)', '5' => 'удалить с облака и с сервера клиники (без восстановления)'],
        'help' => 'Варианты 1–3: оригинал остаётся на сервере клиники, «Выгрузить заново» вернёт документ пациенту. Вариант 5 удаляет и оригинал — восстановить нельзя.',
    ],
    'upload.auto_rejected_files' => [
        'group' => 'intake',
        'type' => 'enum', 'default' => 'keep', 'label' => 'Файлы, отклонённые автоматической проверкой (zip-бомба, не DICOM, дубликат)', 'projects' => ['clinic'], 'ref' => 'П-12',
        'options' => ['keep' => 'не удалять сразу (уберёт воркер по сроку хранения после решения)', 'delete' => 'удалять сразу'],
        'help' => "Касается файлов, которые проверка отклонила или признала дубликатом. Отклонённое хранится после решения столько, сколько задано настройкой buffer.keep_days (0 — бессрочно).",
    ],
    'upload.zip_max_files' => ['group' => 'intake', 'advanced' => true, 'type' => 'int', 'default' => 10000, 'min' => 1, 'max' => 100000, 'label' => 'ZIP исследования: максимум файлов', 'projects' => ['clinic'], 'ref' => 'П-12'],
    'upload.zip_max_unpacked_gb' => ['group' => 'intake', 'advanced' => true, 'type' => 'int', 'default' => 12, 'min' => 1, 'max' => 100, 'label' => 'ZIP исследования: максимальный размер после распаковки, ГБ', 'projects' => ['clinic'], 'ref' => 'П-12'],
    'upload.zip_max_ratio' => ['group' => 'intake', 'advanced' => true, 'type' => 'int', 'default' => 50, 'min' => 2, 'max' => 1000, 'label' => 'ZIP исследования: максимальный коэффициент сжатия (защита от zip-бомб)', 'projects' => ['clinic'], 'ref' => 'П-12'],
    'upload.poll_interval_sec' => ['group' => 'intake', 'advanced' => true, 'type' => 'int', 'default' => 30, 'min' => 5, 'max' => 3600, 'label' => 'Как часто воркер upload-intake опрашивает портал, секунд', 'projects' => ['clinic'], 'ref' => 'П-12'],
];
