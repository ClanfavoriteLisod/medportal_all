<?php
// namespace common\components\handout\tpl

declare(strict_types=1);

namespace common\components\handout\tpl;

/**
 * Условие блока («показывать, если»): `password` — есть, `!password` — нет, `a | b` — любое из, `a & b` — все сразу (& сильнее |). Пусто — всегда.
 */
final class TplExpr
{
    /**
     * @param array<string,bool> $flags
     * @param list<string> $unknown сюда — неизвестные имена условий
     */
    public static function test(string $expr, array $flags, array &$unknown = []): bool
    {
        $expr = trim($expr);
        if ($expr === '') {
            return true;
        }
        foreach (explode('|', $expr) as $or) {
            $all = true;
            foreach (explode('&', $or) as $term) {
                $term = trim($term);
                $neg = str_starts_with($term, '!');
                $name = trim(ltrim($term, '!'));
                if ($name === '') {
                    continue;
                }
                if (!array_key_exists($name, $flags)) {
                    $unknown[] = $name;
                }
                $all = $all && ((bool) ($flags[$name] ?? false) !== $neg);
            }
            if ($all) {
                return true;
            }
        }

        return false;
    }
}
