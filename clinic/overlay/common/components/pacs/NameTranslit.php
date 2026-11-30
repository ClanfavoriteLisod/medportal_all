<?php

declare(strict_types=1);

namespace common\components\pacs;

/**
 * Варианты латинского написания русского/украинского слова: имена в PACS почти всегда латиницей (SKLYARENKO), а ищут кириллицей.
 * У одной буквы несколько общепринятых написаний (я → YA / IA, и → Y / I), поэтому слово даёт несколько вариантов; их число ограничено.
 * Слово без кириллицы возвращается как есть.
 */
final class NameTranslit
{
    /** Буква => варианты написания (первый — самый частый). */
    private const MAP = [
        'а' => ['a'], 'б' => ['b'], 'в' => ['v'], 'г' => ['h', 'g'], 'ґ' => ['g'], 'д' => ['d'], 'е' => ['e'], 'є' => ['ye', 'ie', 'e'], 'ё' => ['yo', 'e'],
        'ж' => ['zh'], 'з' => ['z'], 'и' => ['y', 'i'], 'і' => ['i'], 'ї' => ['yi', 'i'], 'й' => ['y', 'i', 'j'], 'к' => ['k'], 'л' => ['l'], 'м' => ['m'],
        'н' => ['n'], 'о' => ['o'], 'п' => ['p'], 'р' => ['r'], 'с' => ['s'], 'т' => ['t'], 'у' => ['u'], 'ф' => ['f'], 'х' => ['kh', 'h'], 'ц' => ['ts', 'c'],
        'ч' => ['ch'], 'ш' => ['sh'], 'щ' => ['shch', 'sch'], 'ы' => ['y'], 'э' => ['e'], 'ю' => ['yu', 'iu', 'u'], 'я' => ['ya', 'ia', 'a'],
        'ь' => [''], 'ъ' => [''], "'" => [''], 'ʼ' => [''], '’' => [''],
    ];

    /**
     * @return string[] варианты латиницей (в нижнем регистре), не больше $max; для слова без кириллицы — само слово
     */
    public static function variants(string $word, int $max = 12): array
    {
        $word = mb_strtolower(trim($word));
        if ($word === '' || preg_match('/[а-яёіїєґ]/u', $word) !== 1) {
            return $word === '' ? [] : [$word];
        }
        $out = [''];
        foreach (mb_str_split($word) as $ch) {
            $opts = self::MAP[$ch] ?? [$ch];
            $next = [];
            foreach ($out as $prefix) {
                foreach ($opts as $o) {
                    $next[] = $prefix . $o;
                    if (count($next) >= $max * 4) {
                        break 2;
                    }
                }
            }
            $out = array_values(array_unique($next));
            // держим только самые вероятные: порядок в MAP — от частого к редкому, ранние варианты идут первыми
            $out = array_slice($out, 0, $max * 4);
        }

        return array_slice(array_values(array_unique($out)), 0, $max);
    }
}
