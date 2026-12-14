<?php

declare(strict_types=1);

namespace common\components\worker;

/** Журнал и повторы заданий воркеров (скачивание PACS, сжатие, подготовка, архивы, выгрузка): общие правила для всех цепочек. */
final class JobLog
{
    /** Предел журнала задания, символов. */
    public const LIMIT = 20000;

    /** Ограничивает журнал: если он длиннее предела — остаются начало (команда) и конец (итог, код возврата). */
    public static function limit(string $log, int $limit = self::LIMIT): string
    {
        if (mb_strlen($log) <= $limit) {
            return $log;
        }
        $head = (int) ($limit * 0.3);
        $tail = $limit - $head;

        return mb_substr($log, 0, $head) . "\n… (пропущено " . (mb_strlen($log) - $limit) . " символов) …\n" . mb_substr($log, -$tail);
    }

    /** Пауза перед повтором после сбоя, секунд: 1, 2, 3 минуты … */
    public static function retryDelay(int $attempts): int
    {
        return 60 * max(1, $attempts);
    }
}
