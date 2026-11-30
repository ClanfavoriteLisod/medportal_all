<?php

declare(strict_types=1);

/**
 * Хранилища по умолчанию — файлы на диске приложения (LocalStorage): проект работает без ключей S3.
 * Реальные настройки (бакеты S3, ключи) — в common/config/storage-local.php (из environments/*, не в git):
 * он переопределяет эти компоненты.
 *
 *   storage        — «данные» (документы и архивы пациентов)
 *   bufferStorage  — «буфер» (отправки от пациентов)
 *
 * Ссылки LocalStorage подписываются ключом из файла <каталог>.sign-key (создаётся сам при первом обращении).
 * Для реальных пациентов хранилищем должен быть S3 (раздел 7 ТЗ, docs/AWS-S3.md).
 */
// Файлы лежат в каталоге данных runtime/storage_disk (туда монтируется отдельный диск, setup-data-disk.sh; без диска запись ждёт). Каталог — общий runtime в КОРНЕ проекта (алиас @core-runtime, common/config/bootstrap.php), а не @runtime приложения: файл пишет консоль (воркеры), а отдаёт
// веб-часть, и у backend, frontend и console @runtime разные. Если Core без этого алиаса — он задаётся здесь (тот же путь).
if (Yii::getAlias('@core-runtime', false) === false) {
    Yii::setAlias('@core-runtime', dirname(__DIR__, 2) . '/runtime');
}

return [
    'storage' => [
        'class' => \common\components\storage\LocalStorage::class,
        'root' => '@core-runtime/storage_disk/storage/data',
    ],
    'bufferStorage' => [
        'class' => \common\components\storage\LocalStorage::class,
        'root' => '@core-runtime/storage_disk/storage/buffer',
    ],
];
