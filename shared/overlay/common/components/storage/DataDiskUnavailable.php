<?php
// namespace common\components\storage

declare(strict_types=1);

namespace common\components\storage;

/** Диск данных (runtime/storage_disk) не подключён: работа с файлами ждёт его. */
class DataDiskUnavailable extends \RuntimeException
{
}
