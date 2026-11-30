<?php
// namespace common\components\qr

declare(strict_types=1);

namespace common\components\qr;

/**
 * QR-код без внешних библиотек и расширений (для писем: JavaScript в почте не работает, нужна картинка). Режим «байты», коррекция ошибок M,
 * версии 1–10 (до 213 байт); автоматический выбор маски. Результат — матрица или PNG (нужен только zlib).
 * Алгоритм — стандарт ISO/IEC 18004; сверен с независимой реализацией на тестовых данных.
 */
final class QrCode
{
    /** Версия => [ЕС-слов на блок, блоков в группе 1, данных в блоке группы 1, блоков в группе 2, данных в блоке группы 2] для уровня M. */
    private const BLOCKS = [
        1 => [10, 1, 16, 0, 0], 2 => [16, 1, 28, 0, 0], 3 => [26, 1, 44, 0, 0], 4 => [18, 2, 32, 0, 0], 5 => [24, 2, 43, 0, 0],
        6 => [16, 4, 27, 0, 0], 7 => [18, 4, 31, 0, 0], 8 => [22, 2, 38, 2, 39], 9 => [22, 3, 36, 2, 37], 10 => [26, 4, 43, 1, 44],
    ];
    private const ALIGN = [1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30], 6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50]];

    /** Максимум байт данных. */
    public const MAX_BYTES = 213;

    /**
     * @return list<list<bool>>|null матрица (true — тёмный модуль) или null, если данные не помещаются
     */
    public static function matrix(string $data, ?int $forceMask = null): ?array
    {
        $len = strlen($data);
        $version = 0;
        foreach (self::BLOCKS as $v => $b) {
            $cap = $b[1] * $b[2] + $b[3] * $b[4];
            $head = $v <= 9 ? 12 : 20; // 4 бита режима + длина (8 или 16 бит)
            if ($head + 8 * $len <= 8 * $cap) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            return null;
        }
        [$ecLen, $g1, $d1, $g2, $d2] = self::BLOCKS[$version];
        $dataWords = $g1 * $d1 + $g2 * $d2;

        // --- поток данных
        $bits = [];
        $push = static function (int $val, int $n) use (&$bits): void {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $push(0b0100, 4);
        $push($len, $version <= 9 ? 8 : 16);
        for ($i = 0; $i < $len; $i++) {
            $push(ord($data[$i]), 8);
        }
        $cap = $dataWords * 8;
        $push(0, min(4, $cap - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        $words = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $w = 0;
            for ($j = 0; $j < 8; $j++) {
                $w = ($w << 1) | $bits[$i + $j];
            }
            $words[] = $w;
        }
        for ($pad = 0xEC; count($words) < $dataWords; $pad ^= 0xEC ^ 0x11) {
            $words[] = $pad;
        }

        // --- блоки, коды Рида — Соломона, перемежение
        $gen = self::generator($ecLen);
        $blocks = [];
        $ecs = [];
        $pos = 0;
        foreach ([[$g1, $d1], [$g2, $d2]] as [$count, $size]) {
            for ($i = 0; $i < $count; $i++) {
                $blk = array_slice($words, $pos, $size);
                $pos += $size;
                $blocks[] = $blk;
                $ecs[] = self::remainder($blk, $gen);
            }
        }
        $stream = [];
        for ($i = 0; $i < max($d1, $d2); $i++) {
            foreach ($blocks as $blk) {
                if ($i < count($blk)) {
                    $stream[] = $blk[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($ecs as $ec) {
                $stream[] = $ec[$i];
            }
        }

        // --- матрица
        $size = 17 + 4 * $version;
        $m = array_fill(0, $size, array_fill(0, $size, false));
        $fn = array_fill(0, $size, array_fill(0, $size, false)); // служебные модули (маской не затрагиваются)
        self::drawFunction($m, $fn, $version, $size);
        self::drawCodewords($m, $fn, $stream, $size);

        $best = null;
        $bestPenalty = PHP_INT_MAX;
        $bestMask = 0;
        foreach ($forceMask !== null ? [$forceMask] : range(0, 7) as $mask) {
            $t = self::applyMask($m, $fn, $mask, $size);
            self::drawFormat($t, $mask, $size);
            $p = $forceMask !== null ? 0 : self::penalty($t, $size);
            if ($p < $bestPenalty) {
                $bestPenalty = $p;
                $best = $t;
                $bestMask = $mask;
            }
        }

        return $best;
    }

    /** PNG: чёрно-белая картинка, $scale пикселей на модуль, $quiet модулей белого поля. Null — данные не помещаются или нет zlib. */
    public static function png(string $data, int $scale = 4, int $quiet = 4): ?string
    {
        $m = self::matrix($data);
        if ($m === null || !function_exists('gzcompress')) {
            return null;
        }
        $n = count($m);
        $px = ($n + 2 * $quiet) * $scale;
        $raw = '';
        for ($y = 0; $y < $px; $y++) {
            $row = intdiv($y, $scale) - $quiet;
            $bytes = array_fill(0, intdiv($px + 7, 8), 0xFF);
            if ($row >= 0 && $row < $n) {
                for ($x = 0; $x < $px; $x++) {
                    $col = intdiv($x, $scale) - $quiet;
                    if ($col >= 0 && $col < $n && $m[$row][$col]) {
                        $bytes[$x >> 3] &= ~(0x80 >> ($x & 7));
                    }
                }
            }
            $raw .= "\x00" . pack('C*', ...$bytes);
        }
        $chunk = static fn (string $type, string $body): string => pack('N', strlen($body)) . $type . $body . pack('N', crc32($type . $body));

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', pack('NNCCCCC', $px, $px, 1, 0, 0, 0, 0)) . $chunk('IDAT', gzcompress($raw, 9)) . $chunk('IEND', '');
    }

    // ------------------------------------------------------------------ Рид — Соломон (GF(256), полином 0x11D)

    private static function mul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z & 0xFF;
    }

    /** @return list<int> */
    private static function generator(int $degree): array
    {
        $g = array_fill(0, $degree, 0);
        $g[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $g[$j] = self::mul($g[$j], $root);
                if ($j + 1 < $degree) {
                    $g[$j] ^= $g[$j + 1];
                }
            }
            $root = self::mul($root, 2);
        }

        return $g;
    }

    /**
     * @param list<int> $data
     * @param list<int> $gen
     * @return list<int>
     */
    private static function remainder(array $data, array $gen): array
    {
        $r = array_fill(0, count($gen), 0);
        foreach ($data as $b) {
            $f = $b ^ array_shift($r);
            $r[] = 0;
            foreach ($gen as $i => $c) {
                $r[$i] ^= self::mul($c, $f);
            }
        }

        return $r;
    }

    // ------------------------------------------------------------------ рисование

    private static function set(array &$m, array &$fn, int $x, int $y, bool $dark): void
    {
        $m[$y][$x] = $dark;
        $fn[$y][$x] = true;
    }

    private static function drawFunction(array &$m, array &$fn, int $version, int $size): void
    {
        for ($i = 0; $i < $size; $i++) { // полосы синхронизации
            self::set($m, $fn, 6, $i, $i % 2 === 0);
            self::set($m, $fn, $i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$size - 4, 3], [3, $size - 4]] as [$cx, $cy]) { // поисковые узоры с разделителями
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $size && $y >= 0 && $y < $size) {
                        $d = max(abs($dx), abs($dy));
                        self::set($m, $fn, $x, $y, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        $a = self::ALIGN[$version];
        $n = count($a);
        for ($i = 0; $i < $n; $i++) { // выравнивающие узоры
            for ($j = 0; $j < $n; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $n - 1) || ($i === $n - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        self::set($m, $fn, $a[$i] + $dx, $a[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        self::drawFormat($m, 0, $size, $fn); // место под формат (значение перезапишется)
        if ($version >= 7) { // код версии
            $rem = $version;
            for ($i = 0; $i < 12; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
            }
            $bits = ($version << 12) | $rem;
            for ($i = 0; $i < 18; $i++) {
                $bit = (($bits >> $i) & 1) === 1;
                $a1 = $size - 11 + $i % 3;
                $b1 = intdiv($i, 3);
                self::set($m, $fn, $a1, $b1, $bit);
                self::set($m, $fn, $b1, $a1, $bit);
            }
        }
    }

    private static function drawFormat(array &$m, int $mask, int $size, ?array &$fn = null): void
    {
        $data = (0 << 3) | $mask; // уровень M = 00
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $get = static fn (int $i): bool => (($bits >> $i) & 1) === 1;
        $put = static function (int $x, int $y, bool $v) use (&$m, &$fn): void {
            $m[$y][$x] = $v;
            if ($fn !== null) {
                $fn[$y][$x] = true;
            }
        };
        for ($i = 0; $i <= 5; $i++) {
            $put(8, $i, $get($i));
        }
        $put(8, 7, $get(6));
        $put(8, 8, $get(7));
        $put(7, 8, $get(8));
        for ($i = 9; $i < 15; $i++) {
            $put(14 - $i, 8, $get($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $put($size - 1 - $i, 8, $get($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $put(8, $size - 15 + $i, $get($i));
        }
        $put(8, $size - 8, true); // всегда тёмный модуль
    }

    /** @param list<int> $stream */
    private static function drawCodewords(array &$m, array $fn, array $stream, int $size): void
    {
        $i = 0;
        $total = count($stream) * 8;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $up = ((($right + 1) & 2) === 0);
                    $y = $up ? $size - 1 - $vert : $vert;
                    if (!$fn[$y][$x] && $i < $total) {
                        $m[$y][$x] = (($stream[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private static function applyMask(array $m, array $fn, int $mask, int $size): array
    {
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                $inv = match ($mask) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($inv && !$fn[$y][$x]) {
                    $m[$y][$x] = !$m[$y][$x];
                }
            }
        }

        return $m;
    }

    private static function penalty(array $m, int $size): int
    {
        $score = 0;
        $dark = 0;
        for ($pass = 0; $pass < 2; $pass++) { // строки, затем столбцы
            for ($a = 0; $a < $size; $a++) {
                $line = [];
                for ($b = 0; $b < $size; $b++) {
                    $line[] = $pass === 0 ? $m[$a][$b] : $m[$b][$a];
                }
                $run = 1;
                for ($b = 1; $b < $size; $b++) {
                    if ($line[$b] === $line[$b - 1]) {
                        $run++;
                        if ($run === 5) {
                            $score += 3;
                        } elseif ($run > 5) {
                            $score++;
                        }
                    } else {
                        $run = 1;
                    }
                }
                // шаблон 1:1:3:1:1 с белым полем (1011101 + 0000 с любой стороны)
                for ($b = 0; $b + 11 <= $size; $b++) {
                    $s = '';
                    for ($k = 0; $k < 11; $k++) {
                        $s .= $line[$b + $k] ? '1' : '0';
                    }
                    if ($s === '10111010000' || $s === '00001011101') {
                        $score += 40;
                    }
                }
            }
        }
        for ($y = 0; $y < $size - 1; $y++) { // блоки 2x2
            for ($x = 0; $x < $size - 1; $x++) {
                if ($m[$y][$x] === $m[$y][$x + 1] && $m[$y][$x] === $m[$y + 1][$x] && $m[$y][$x] === $m[$y + 1][$x + 1]) {
                    $score += 3;
                }
            }
        }
        foreach ($m as $row) {
            foreach ($row as $v) {
                $dark += $v ? 1 : 0;
            }
        }
        $total = $size * $size;
        $k = intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) - 1;

        return $score + max(0, $k) * 10;
    }
}
