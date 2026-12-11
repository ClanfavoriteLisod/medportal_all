<?php

declare(strict_types=1);

namespace common\components\upload;

/**
 * Расчёт докачки (загрузка большого ZIP по частям): размер части, сколько частей, какие уже есть, какие нужно добрать и можно ли собирать объект.
 * Чистая логика без обращений к хранилищу: список частей приходит от хранилища (ListParts).
 */
final class MultipartPlan
{
    /** Минимальный размер части (кроме последней) у S3. */
    public const MIN_PART = 5 * 1048576;
    /** Предел числа частей у S3. */
    public const MAX_PARTS = 10000;

    /** Размер части: желаемый, но не меньше минимума и так, чтобы частей было не больше предела. */
    public static function partSize(int $size, int $preferred): int
    {
        $ps = max(self::MIN_PART, $preferred);
        $need = (int) ceil(max(1, $size) / self::MAX_PARTS);
        if ($need > $ps) {
            $ps = (int) (ceil($need / 1048576) * 1048576);
        }

        return $ps;
    }

    public static function count(int $size, int $partSize): int
    {
        return max(1, (int) ceil($size / $partSize));
    }

    /** Ожидаемый размер части n (с 1): все полные, последняя — остаток. */
    public static function expectedSize(int $n, int $size, int $partSize): int
    {
        $count = self::count($size, $partSize);
        if ($n < 1 || $n > $count) {
            return 0;
        }

        return $n < $count ? $partSize : $size - ($count - 1) * $partSize;
    }

    /**
     * @param array<int,array{size:int,etag:string}> $listed части, которые есть в хранилище
     * @return array{count:int,done:int[],missing:int[],bytes:int,complete:bool}
     *         done — части нужного размера; missing — каких нет или размер не тот (их нужно загрузить заново, повторная загрузка заменяет часть);
     *         bytes — сколько байт уже на месте; complete — можно собирать объект
     */
    public static function check(int $size, int $partSize, array $listed): array
    {
        $count = self::count($size, $partSize);
        $done = [];
        $missing = [];
        $bytes = 0;
        for ($n = 1; $n <= $count; $n++) {
            if (isset($listed[$n]) && $listed[$n]['size'] === self::expectedSize($n, $size, $partSize) && $listed[$n]['etag'] !== '') {
                $done[] = $n;
                $bytes += $listed[$n]['size'];
            } else {
                $missing[] = $n;
            }
        }

        return ['count' => $count, 'done' => $done, 'missing' => $missing, 'bytes' => $bytes, 'complete' => $missing === []];
    }

    /** @param array<int,array{size:int,etag:string}> $listed @return array<int,string> номер части => ETag, только части 1..N (лишние отбрасываются) */
    public static function etags(int $size, int $partSize, array $listed): array
    {
        $out = [];
        for ($n = 1, $c = self::count($size, $partSize); $n <= $c; $n++) {
            if (isset($listed[$n])) {
                $out[$n] = $listed[$n]['etag'];
            }
        }

        return $out;
    }
}
