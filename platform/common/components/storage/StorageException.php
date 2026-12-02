<?php

namespace common\components\storage;

use RuntimeException;

/** Ошибка работы с хранилищем файлов (сеть, права, нет объекта). */
class StorageException extends RuntimeException
{
}
