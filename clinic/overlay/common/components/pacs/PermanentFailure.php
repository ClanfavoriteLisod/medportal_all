<?php

declare(strict_types=1);

namespace common\components\pacs;

/** Ошибка, при которой повтор скачивания бесполезен (нет исследования, оно недоступно, не заданы настройки). */
final class PermanentFailure extends \RuntimeException
{
}
