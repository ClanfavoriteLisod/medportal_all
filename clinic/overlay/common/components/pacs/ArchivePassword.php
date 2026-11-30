<?php

declare(strict_types=1);

namespace common\components\pacs;

/** Пароль архива: простой, только цифры (6–8), чтобы пациент мог набрать его без ошибок; первая цифра не ноль. */
final class ArchivePassword
{
    public const MIN = 6;
    public const MAX = 8;

    public static function generate(int $length = 6): string
    {
        $length = max(self::MIN, min(self::MAX, $length));
        $p = (string) random_int(1, 9);
        for ($i = 1; $i < $length; $i++) {
            $p .= (string) random_int(0, 9);
        }

        return $p;
    }
}
