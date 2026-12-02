<?php

declare(strict_types=1);

namespace common\components\upload;

/**
 * Чтение заголовка DICOM-файла (только начало файла, пиксели не читаются): UID исследования/серии/снимка, модальность, дата, описание, пациент.
 * Без зависимостей — безопасно запускать на недоверенных файлах: чтение ограничено переданными байтами, вложенность последовательностей — глубиной.
 * Поддерживаются Explicit/Implicit VR Little Endian (с преамбулой Part 10 и без неё). Big Endian и Deflated — «не разобрано».
 */
final class DicomHeader
{
    public const MAX_BYTES = 524288;
    private const MAX_DEPTH = 8;
    private const LONG_VR = ['OB' => 1, 'OW' => 1, 'OF' => 1, 'OD' => 1, 'OL' => 1, 'OV' => 1, 'SQ' => 1, 'UT' => 1, 'UN' => 1, 'UC' => 1, 'UR' => 1, 'SV' => 1, 'UV' => 1];
    private const TS_IMPLICIT = '1.2.840.10008.1.2';
    private const TS_BIG = '1.2.840.10008.1.2.2';
    private const TS_DEFLATED = '1.2.840.10008.1.2.1.99';

    public const T_SOP_CLASS = '00080016';
    public const T_SOP_INSTANCE = '00080018';
    public const T_STUDY_DATE = '00080020';
    public const T_MODALITY = '00080060';
    public const T_STUDY_DESC = '00081030';
    public const T_CHARSET = '00080005';
    public const T_PATIENT_NAME = '00100010';
    public const T_PATIENT_ID = '00100020';
    public const T_PATIENT_DOB = '00100030';
    public const T_STUDY_UID = '0020000D';
    public const T_SERIES_UID = '0020000E';

    /**
     * @return array{ok:bool,reason:?string,tags:array<string,string>}
     */
    public static function parse(string $b): array
    {
        $len = strlen($b);
        $pos = 0;
        $tags = [];
        $ts = null;
        if ($len >= 132 && substr($b, 128, 4) === 'DICM') {
            $pos = 132;
            // метаинформация (группа 0002) — всегда Explicit VR Little Endian
            while ($pos + 8 <= $len && self::u16($b, $pos) === 0x0002) {
                $el = self::element($b, $pos, true, $len);
                if ($el === null) {
                    return self::fail('обрезанная метаинформация');
                }
                [$g, $e, $vr, $vlen, $vpos, $next] = $el;
                if ($g === 0x0002 && $e === 0x0010) {
                    $ts = rtrim(substr($b, $vpos, min($vlen, 64)), "\0 ");
                }
                $pos = $next;
            }
            if ($ts === self::TS_BIG) {
                return self::fail('Big Endian не разбирается');
            }
            if ($ts === self::TS_DEFLATED) {
                return self::fail('Deflated не разбирается');
            }
            $explicit = $ts !== self::TS_IMPLICIT;
        } else {
            // без преамбулы: набор начинается с группы 0008 (или 0002); явный VR угадывается по двум буквам после тега
            if ($len < 12 || self::u16($b, 0) > 0x0020 || (self::u16($b, 0) & 1) === 1) {
                return self::fail('это не DICOM');
            }
            $explicit = ctype_upper($b[4] ?? '') && ctype_upper($b[5] ?? '');
        }

        $guard = 0;
        while ($pos + 8 <= $len && $guard++ < 2000) {
            $g = self::u16($b, $pos);
            $e = self::u16($b, $pos + 2);
            if ($g > 0x0020 || ($g === 0x0020 && $e > 0x000E)) {
                break; // дальше только пиксели/прочее — нужное прочитано
            }
            $el = self::element($b, $pos, $explicit, $len);
            if ($el === null) {
                break;
            }
            [$g, $e, $vr, $vlen, $vpos, $next] = $el;
            if ($vlen !== null && $vpos + $vlen <= $len && $vlen <= 1024 && self::wanted($g, $e)) {
                $tags[sprintf('%04X%04X', $g, $e)] = self::text(substr($b, $vpos, $vlen), $vr);
            }
            if ($next === null) { // undefined length: последовательность — пропускаем вложенное
                $next = self::skipUndefined($b, $vpos, $explicit, $len, 0);
                if ($next === null) {
                    break;
                }
            }
            $pos = $next;
        }
        if (isset($tags[self::T_CHARSET]) || $tags !== []) {
            $tags = self::decodeNames($tags);
        }
        if (!isset($tags[self::T_STUDY_UID]) || $tags[self::T_STUDY_UID] === '') {
            return ['ok' => false, 'reason' => 'нет StudyInstanceUID', 'tags' => $tags];
        }

        return ['ok' => true, 'reason' => null, 'tags' => $tags];
    }

    public static function validUid(string $uid): bool
    {
        return preg_match('/^[0-9]+(\.[0-9]+)*$/', $uid) === 1 && strlen($uid) <= 64;
    }

    private static function wanted(int $g, int $e): bool
    {
        return in_array(sprintf('%04X%04X', $g, $e), [self::T_SOP_CLASS, self::T_SOP_INSTANCE, self::T_STUDY_DATE, self::T_MODALITY, self::T_STUDY_DESC, self::T_CHARSET,
            self::T_PATIENT_NAME, self::T_PATIENT_ID, self::T_PATIENT_DOB, self::T_STUDY_UID, self::T_SERIES_UID], true);
    }

    /** @return array{0:int,1:int,2:string,3:?int,4:int,5:?int}|null группа, элемент, VR, длина (null — не определена), позиция значения, позиция следующего (null — не определена) */
    private static function element(string $b, int $pos, bool $explicit, int $len): ?array
    {
        if ($pos + 8 > $len) {
            return null;
        }
        $g = self::u16($b, $pos);
        $e = self::u16($b, $pos + 2);
        $isItem = $g === 0xFFFE;
        if ($explicit && !$isItem) {
            $vr = substr($b, $pos + 4, 2);
            if (!ctype_upper($vr)) {
                return null;
            }
            if (isset(self::LONG_VR[$vr])) {
                if ($pos + 12 > $len) {
                    return null;
                }
                $vlen = self::u32($b, $pos + 8);
                $vpos = $pos + 12;
            } else {
                $vlen = self::u16($b, $pos + 6);
                $vpos = $pos + 8;
            }
        } else {
            $vr = '';
            $vlen = self::u32($b, $pos + 4);
            $vpos = $pos + 8;
        }
        if ($vlen === 0xFFFFFFFF) {
            return [$g, $e, $vr, null, $vpos, null];
        }
        if ($vpos + $vlen < $vpos) {
            return null;
        }

        return [$g, $e, $vr, $vlen, $vpos, $vpos + $vlen];
    }

    /** Позиция после последовательности/элемента неопределённой длины; null — не удалось (обрыв, слишком глубоко). */
    private static function skipUndefined(string $b, int $pos, bool $explicit, int $len, int $depth): ?int
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }
        $guard = 0;
        while ($pos + 8 <= $len && $guard++ < 100000) {
            $g = self::u16($b, $pos);
            $e = self::u16($b, $pos + 2);
            $l = self::u32($b, $pos + 4);
            if ($g === 0xFFFE && $e === 0xE0DD) {
                return $pos + 8;               // конец последовательности
            }
            if ($g === 0xFFFE && $e === 0xE000) { // элемент последовательности
                if ($l === 0xFFFFFFFF) {
                    $pos = self::skipItem($b, $pos + 8, $explicit, $len, $depth + 1);
                    if ($pos === null) {
                        return null;
                    }
                } else {
                    $pos += 8 + $l;
                }
                continue;
            }

            return null;
        }

        return null;
    }

    private static function skipItem(string $b, int $pos, bool $explicit, int $len, int $depth): ?int
    {
        $guard = 0;
        while ($pos + 8 <= $len && $guard++ < 100000) {
            if (self::u16($b, $pos) === 0xFFFE && self::u16($b, $pos + 2) === 0xE00D) {
                return $pos + 8;
            }
            $el = self::element($b, $pos, $explicit, $len);
            if ($el === null) {
                return null;
            }
            if ($el[5] === null) {
                $n = self::skipUndefined($b, $el[4], $explicit, $len, $depth + 1);
                if ($n === null) {
                    return null;
                }
                $pos = $n;
            } else {
                $pos = $el[5];
            }
        }

        return null;
    }

    private static function text(string $v, string $vr): string
    {
        if (in_array($vr, ['US', 'UL', 'SS', 'SL', 'FL', 'FD', 'OB', 'OW', 'AT', 'SQ', 'UN'], true)) {
            return '';
        }

        return trim($v, "\0 \t\r\n");
    }

    /** Имена в кодировке из SpecificCharacterSet → UTF-8 (кириллица в ISO_IR 144, 192, Windows-1251). */
    private static function decodeNames(array $tags): array
    {
        $cs = strtoupper(trim(explode('\\', (string) ($tags[self::T_CHARSET] ?? ''))[0]));
        $from = match (true) {
            $cs === 'ISO_IR 192' => null,
            str_contains($cs, 'IR 144') => 'ISO-8859-5',
            str_contains($cs, 'IR 100') => 'ISO-8859-1',
            str_contains($cs, 'IR 101') => 'ISO-8859-2',
            str_contains($cs, '1251') => 'Windows-1251',
            default => null,
        };
        foreach ([self::T_PATIENT_NAME, self::T_STUDY_DESC] as $k) {
            if (isset($tags[$k]) && $tags[$k] !== '') {
                if ($from !== null) {
                    $c = @iconv($from, 'UTF-8//IGNORE', $tags[$k]);
                    $tags[$k] = $c === false ? $tags[$k] : $c;
                }
                if (!mb_check_encoding($tags[$k], 'UTF-8')) {
                    $tags[$k] = mb_convert_encoding($tags[$k], 'UTF-8', 'ISO-8859-1');
                }
            }
        }

        return $tags;
    }

    private static function u16(string $b, int $p): int
    {
        return ord($b[$p]) | (ord($b[$p + 1]) << 8);
    }

    private static function u32(string $b, int $p): int
    {
        return ord($b[$p]) | (ord($b[$p + 1]) << 8) | (ord($b[$p + 2]) << 16) | (ord($b[$p + 3]) << 24);
    }

    private static function fail(string $reason): array
    {
        return ['ok' => false, 'reason' => $reason, 'tags' => []];
    }
}
