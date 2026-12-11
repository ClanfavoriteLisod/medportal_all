<?php
// namespace common\components\handout

declare(strict_types=1);

namespace common\components\handout;

/** Документ не напечатать и не отправить: нечего печатать, нет адреса, почта не приняла письмо. Сообщение — сотруднику, на его языке. */
final class HandoutException extends \RuntimeException
{
}
