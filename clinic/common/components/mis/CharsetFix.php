<?php

declare(strict_types=1);

namespace common\components\mis;

/**
 * Кодировки МИС. Внутри системы всё в UTF-8.
 *
 *  none              источник уже отдаёт UTF-8 (Doctor Eleks, nvarchar; для FreeTDS: client charset = UTF-8)
 *  cp1251            источник отдаёт текст в cp1251 байтами как есть (ARIA через pdo_dblib без перекодировки на стороне FreeTDS)
 *  cp1252_as_cp1251  ARIA: в базе байты cp1251, а сервер считает их cp1252 и отдаёт драйверу как латиницу с диакритикой
 *                    («Ïðèâåò»). Старый код чинил это iconv(…, 'cp1252'), получая байты cp1251; мы доводим до UTF-8.
 *
 * Режим задаётся на подразделении (настройка источника), а не угадывается: mb_detect_encoding ненадёжен на коротких строках.
 */
final class CharsetFix
{
    public const NONE = 'none';
    public const CP1251 = 'cp1251';
    public const CP1252_AS_CP1251 = 'cp1252_as_cp1251';

    public static function fix(?string $value, string $mode): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($mode === self::CP1251) {
            $converted = @iconv('CP1251', 'UTF-8//IGNORE', $value);
            if ($converted !== false) {
                $value = $converted;
            }
        } elseif ($mode === self::CP1252_AS_CP1251) {
            $bytes = @iconv('UTF-8', 'CP1252//IGNORE', $value);
            if ($bytes !== false && $bytes !== '') {
                $converted = @iconv('CP1251', 'UTF-8//IGNORE', $bytes);
                if ($converted !== false) {
                    $value = $converted;
                }
            }
        } elseif ($mode !== self::NONE) {
            throw new \InvalidArgumentException("Неизвестный режим кодировки: $mode");
        }

        return self::normalize($value);
    }

    /** Недопустимые последовательности UTF-8 (обрыв посреди буквы, байты чужой кодировки) заменяются на «?»: иначе MySQL отвергает значение. */
    public static function scrub(string $value): string
    {
        if (function_exists('mb_scrub')) {
            return mb_scrub($value, 'UTF-8');
        }

        return (string) @iconv('UTF-8', 'UTF-8//IGNORE', $value);
    }

    /** Типографский апостроф и cp1252-0x92 → обычный «'» (как в старом коде), пробелы по краям убираем; куски, испорченные кодировкой, чиним. */
    public static function normalize(string $value): string
    {
        return trim(self::repairRuns(str_replace(["\u{2019}", "\u{02BC}", "\u{2018}"], "'", self::scrub($value))));
    }

    /**
     * Строка, в которой часть текста — кириллица cp1251, прочитанная как cp1252 («Òåðíîïiëüñüêà î?» вместо «Тернопільська о?»), а остальное уже нормальное
     * («Ukraine, Òåðíîïiëüñüêà î?, м.Тернопіль»): режим кодировки целой строки тут не поможет. Чиним только такие куски: подряд идущие символы À–ÿ
     * (не меньше трёх, из них хотя бы две буквы), которые после обратного перекодирования целиком становятся кириллицей. Обычный текст
     * с редкими акцентами («café», «Zürich») не трогаем: в нём таких последовательностей нет.
     */
    public static function repairRuns(string $value): string
    {
        if ($value === '' || !preg_match('/[\x{00C0}-\x{00FF}]/u', $value)) {
            return $value;
        }
        $cls = '[\x{00C0}-\x{00FF}\x{00B3}\x{00B2}\x{00BF}\x{00AA}\x{00BA}\x{00B4}\x{00A5}iI\']';
        $out = preg_replace_callback('/(?<![\p{L}])' . $cls . '{3,}(?![\p{L}])|' . $cls . '{3,}/u', static function (array $m): string {
            $run = $m[0];
            if (preg_match_all('/[\x{00C0}-\x{00FF}]/u', $run) < 2) {
                return $run;
            }
            $bytes = @iconv('UTF-8', 'CP1252//IGNORE', $run);
            $text = $bytes === false || $bytes === '' ? false : @iconv('CP1251', 'UTF-8//IGNORE', $bytes);
            if ($text === false || !preg_match('/^[\p{Cyrillic}iI\']+$/u', $text) || preg_match_all('/\p{Cyrillic}/u', $text) < 3) {
                return $run;
            }

            return strtr($text, ['i' => 'і', 'I' => 'І']);
        }, $value);

        $out = $out ?? $value;
        // обрезанный хвост («Тернопільська î?» — «об» потерялось на «?»): одиночный символ À–ÿ сразу после исправленного слова
        $out = preg_replace_callback('/(?<=\p{Cyrillic}) ([\x{00C0}-\x{00FF}])(?=\?|[,;.]|$)/u', static function (array $m): string {
            $b = @iconv('UTF-8', 'CP1252//IGNORE', $m[1]);
            $t = $b === false || $b === '' ? false : @iconv('CP1251', 'UTF-8//IGNORE', $b);

            return $t !== false && preg_match('/^\p{Cyrillic}$/u', $t) ? ' ' . $t : $m[0];
        }, $out);

        return $out ?? $value;
    }
}
