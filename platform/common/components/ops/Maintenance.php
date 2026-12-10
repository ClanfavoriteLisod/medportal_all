<?php

declare(strict_types=1);

namespace common\components\ops;

use Yii;

/**
 * Режим обслуживания приложения (spec/BACKUP-UPDATE.md, 1.3): файл @core-runtime/maintenance.json (кто, когда, зачем, до какого времени).
 * Пока он есть: веб отвечает 503 «Идут технические работы» (кроме страницы хода заявки для того, кто её запустил), воркеры пропускают проходы.
 * Ставит и снимает исполнитель заявки; «залипший» флаг (дольше 2 ч без работающей заявки) — `php yii ops/maintenance off`.
 * Не зависит от базы: проверка — только чтение файла.
 */
final class Maintenance
{
    public const STALE = 7200;

    public static function file(): string
    {
        return Yii::getAlias('@core-runtime') . '/maintenance.json';
    }

    /** @return array{by:?int,at:int,reason:string,job:?int,until:?int}|null */
    public static function state(): ?array
    {
        $f = self::file();
        if (!is_file($f)) {
            return null;
        }
        $s = json_decode((string) @file_get_contents($f), true);

        return is_array($s) ? $s + ['by' => null, 'at' => (int) @filemtime($f), 'reason' => '', 'job' => null, 'until' => null] : ['by' => null, 'at' => (int) @filemtime($f), 'reason' => '', 'job' => null, 'until' => null];
    }

    public static function active(): bool
    {
        return is_file(self::file());
    }

    public static function on(string $reason, ?int $by = null, ?int $job = null, ?int $until = null): void
    {
        $dir = dirname(self::file());
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = self::file() . '.tmp';
        file_put_contents($tmp, json_encode(['by' => $by, 'at' => time(), 'reason' => $reason, 'job' => $job, 'until' => $until], JSON_UNESCAPED_UNICODE));
        @chmod($tmp, 0664);
        rename($tmp, self::file());
    }

    public static function off(): void
    {
        @unlink(self::file());
    }
}
