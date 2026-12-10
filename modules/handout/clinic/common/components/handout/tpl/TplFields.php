<?php
// namespace common\components\handout\tpl

declare(strict_types=1);

namespace common\components\handout\tpl;

/**
 * Поля блоков: типы, значения на языке документа, подстановки.
 *
 * Текстовые поля (text, textarea, markdown, code) переводятся: значение — строка (одна на все языки) или {"uk": …, "ru": …, "en": …}.
 * В них работают подстановки данных пациента `{name}` и вставка по условию `{if password}…{/if}` (`{if !link}` — если нет).
 */
final class TplFields
{
    public const TYPES = ['text', 'textarea', 'markdown', 'code', 'color', 'number', 'select', 'bool', 'image'];
    public const TRANSLATED = ['text', 'textarea', 'markdown', 'code'];

    /** Подписи типов полей (редактор типов блоков). */
    public const LABELS = [
        'text' => 'строка (переводится)', 'textarea' => 'несколько строк (переводится)', 'markdown' => 'текст с разметкой Markdown (переводится)',
        'code' => 'HTML (переводится)', 'color' => 'цвет', 'number' => 'число', 'select' => 'выбор из вариантов (options)', 'bool' => 'да/нет', 'image' => 'картинка (из загруженных)',
    ];

    public static function empty(string $type): mixed
    {
        return match ($type) {
            'bool' => false,
            'number' => 0,
            default => '',
        };
    }

    /** Значение поля на языке (переводимое — по языку, нет перевода — украинский, затем любой). */
    public static function lang(mixed $v, string $lang): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        foreach ([$lang, 'uk', 'ru', 'en'] as $l) {
            if (isset($v[$l]) && is_scalar($v[$l])) {
                return $v[$l];
            }
        }

        return '';
    }

    /**
     * Настройки блока на языке: значения из документа или умолчания типа; в переводимых — подстановки.
     *
     * @param list<array> $fields поля типа
     * @param list<string> $warnings
     * @return array<string,mixed>
     */
    public static function resolve(array $fields, array $set, string $lang, array $vars, array $flags, array &$warnings): array
    {
        $out = [];
        foreach ($fields as $f) {
            $v = self::lang(array_key_exists($f['key'], $set) ? $set[$f['key']] : $f['default'], $lang);
            $out[$f['key']] = match ($f['type']) {
                'bool' => (bool) $v,
                'number' => is_numeric($v) ? $v + 0 : 0,
                'text', 'textarea', 'markdown', 'code' => self::sub((string) $v, $vars, $flags, $warnings),
                'select' => array_key_exists((string) $v, $f['options']) ? (string) $v : (string) $f['default'],
                default => (string) $v,
            };
        }

        return $out;
    }

    /** Подстановки в тексте: {if флаг}…{/if} (без вложенности), затем {имя}. */
    public static function sub(string $s, array $vars, array $flags, array &$warnings): string
    {
        $s = (string) preg_replace_callback('/\{if\s+([^}]+)\}(.*?)\{\/if\}/su', static function (array $m) use ($flags, &$warnings): string {
            $unknown = [];
            $ok = TplExpr::test($m[1], $flags, $unknown);
            foreach ($unknown as $u) {
                $warnings[] = 'Неизвестное условие «' . $u . '» в {if ' . trim($m[1]) . '}.';
            }

            return $ok ? $m[2] : '';
        }, $s);

        return (string) preg_replace_callback('/\{([a-z_][a-z0-9_]*)\}/', static function (array $m) use ($vars, &$warnings): string {
            if (!array_key_exists($m[1], $vars)) {
                $warnings[] = 'Неизвестная подстановка {' . $m[1] . '}.';

                return $m[0];
            }

            return (string) $vars[$m[1]];
        }, $s);
    }
}
