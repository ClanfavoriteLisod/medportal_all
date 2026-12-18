<?php

declare(strict_types=1);

/**
 * Хранилища по умолчанию — файлы на диске приложения (Storage\Drivers\Local): проект работает без ключей S3.
 * Реальные настройки (бакеты S3, ключи) — в common/config/storage-local.php (из environments/*, не в git):
 * он переопределяет эти компоненты.
 *
 *   storage        — «данные» (документы и архивы пациентов)
 *   bufferStorage  — «буфер» (отправки от пациентов)
 *
 * Ссылки Storage\Drivers\Local подписываются ключом из файла <каталог>.sign-key (создаётся сам при первом обращении).
 * Для реальных пациентов хранилищем должен быть S3 (раздел 7 ТЗ, docs/AWS-S3.md).
 */
// Файлы лежат в каталоге данных runtime/storage_disk (туда монтируется отдельный диск, setup-data-disk.sh; без диска запись ждёт). Каталог — общий runtime в КОРНЕ проекта (алиас @core-runtime задаёт основа, common/config/bootstrap.php), а не @runtime приложения: файл пишет консоль (воркеры), а отдаёт
// веб-часть, и у backend, frontend и console @runtime разные.

return [
    'storage' => [
        'class' => \Medportal\Storage\Drivers\Local::class,
        'root' => '@core-runtime/storage_disk/storage/data',
    ],
    'bufferStorage' => [
        'class' => \Medportal\Storage\Drivers\Local::class,
        'root' => '@core-runtime/storage_disk/storage/buffer',
    ],
];
