<?php
// namespace common\components\pdf

declare(strict_types=1);

namespace common\components\pdf;

/** PDF или JPG не собран: нет программы или библиотеки, ошибка движка. Сообщение — по-русски, для журнала и сотрудника. */
final class PdfException extends \RuntimeException
{
}
