<?php

declare(strict_types=1);

namespace common\components\upload;

/**
 * Сверка ФИО и даты рождения из заголовка DICOM с данными пациента кабинета. Результат — только предупреждение медадмину: решает человек.
 * Имя в DICOM обычно латиницей («Shevchenko^Taras»), у пациента — кириллицей: обе записи приводятся к латинице и сравниваются по фамилии
 * с допуском на разночтения транслитерации (kh/h, y/i, ts/c…).
 */
final class NameMatch
{
    private const MAP = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'h', 'ґ' => 'g', 'д' => 'd', 'е' => 'e', 'є' => 'ye', 'ж' => 'zh', 'з' => 'z', 'и' => 'y', 'і' => 'i', 'ї' => 'yi', 'й' => 'y',
        'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u', 'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch',
        'ш' => 'sh', 'щ' => 'shch', 'ь' => '', 'ю' => 'yu', 'я' => 'ya', 'ы' => 'y', 'э' => 'e', 'ё' => 'yo', 'ъ' => '',
    ];

    /** @return 'match'|'mismatch'|'unknown' */
    public static function names(string $dicomName, string $fullName): string
    {
        $a = self::surnames($dicomName, '^');
        $b = self::surnames($fullName, ' ');
        if ($a === [] || $b === []) {
            return 'unknown';
        }
        foreach ($a as $x) {
            foreach ($b as $y) {
                if (self::similar($x, $y)) {
                    return 'match';
                }
            }
        }

        return 'mismatch';
    }

    /** @return 'match'|'mismatch'|'unknown' даты в формате ГГГГ-ММ-ДД */
    public static function dob(?string $a, ?string $b): string
    {
        $a = $a === null ? '' : substr($a, 0, 10);
        $b = $b === null ? '' : substr($b, 0, 10);
        if ($a === '' || $b === '') {
            return 'unknown';
        }

        return $a === $b ? 'match' : 'mismatch';
    }

    public static function translit(string $s): string
    {
        return strtr(mb_strtolower($s), self::MAP);
    }

    /**
     * Кандидаты на фамилию. DICOM «Фамилия^Имя^…» — первая часть; запись без «^» ненадёжна («Ivan Kravchuk»), берутся первое и последнее слова.
     * ФИО пациента кабинета — «Фамилия Имя Отчество»: фамилия первая.
     */
    private static function surnames(string $name, string $sep): array
    {
        $caret = $sep === '^' && str_contains($name, '^');
        $clean = trim(str_replace(['^', ',', '.'], ' ', $name));
        $parts = array_values(array_filter(preg_split('/\s+/u', $clean) ?: [], static fn($p) => $p !== ''));
        if ($parts === []) {
            return [];
        }
        $out = [self::key($parts[0])];
        if ($sep === '^' && !$caret && count($parts) > 1) {
            $out[] = self::key($parts[count($parts) - 1]);
        }

        return array_values(array_filter(array_unique($out), static fn($k) => strlen($k) >= 2));
    }

    /** Ключ сравнения: латиница без гласных-вариантов и удвоений (shevchenko ≈ schevchenko ≈ szewczenko). */
    private static function key(string $w): string
    {
        $w = self::translit($w);
        $w = strtr($w, ['ё' => 'e', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ł' => 'l', 'ż' => 'z', 'ń' => 'n', 'ś' => 's', 'ć' => 'c', 'ą' => 'a', 'ę' => 'e']);
        $w = preg_replace('/[^a-z]/', '', $w) ?? '';
        $w = str_replace(['shch', 'sch', 'sz', 'sh'], 'S', $w);
        $w = str_replace(['kh', 'ch', 'cz', 'ts'], ['H', 'C', 'C', 'C'], $w);
        $w = str_replace(['zh', 'j'], 'Z', $w);
        $w = preg_replace('/(ye|ie|ya|ia|yu|iu|yi|y|w)/', 'i', $w) ?? $w;
        $w = str_replace(['h', 'c', 'x', 'q'], ['H', 'C', 'ks', 'k'], $w);
        $w = preg_replace('/(.)\1+/', '$1', $w) ?? $w;

        return strtolower($w);
    }

    private static function similar(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $max = max(strlen($a), strlen($b));
        if ($max < 3) {
            return false;
        }

        return levenshtein($a, $b) / $max <= 0.25;
    }
}
