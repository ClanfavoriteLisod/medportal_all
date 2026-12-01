<?php

/**
 * Хранилища файлов (Amazon S3). Файл копируется командой `php init` ОДИН раз (skipFiles) и не попадает в git:
 * здесь лежат ключи. Пока возвращается пустой массив — файлы хранятся на диске сервера (LocalStorage, runtime/storage_disk/storage), без облака.
 *
 *   storage        — бакет «данные» (документы и архивы пациентов)
 *   bufferStorage  — бакет «буфер» (отправки пациентов)
 *
 * Пример:
 *
 * return [
 *     'storage' => [
 *         'class' => \common\components\storage\S3Storage::class,
 *         'bucket' => 'имя-бакета-данных',
 *         'region' => 'eu-central-1',
 *         'key' => 'ключ доступа', 'secret' => 'секрет',
 *         'encryption' => 'AES256',
 *     ],
 *     'bufferStorage' => [ ... то же для бакета «буфер» ... ],
 * ];
 */
return [
];
