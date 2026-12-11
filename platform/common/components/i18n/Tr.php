<?php
// namespace common\components\i18n

namespace common\components\i18n;

use Yii;

/**
 * Тексты интерфейса, которые сохраняются в БД (ошибки, причины, примечания, журнал), хранятся КОДАМИ, а не русским текстом.
 * В коде текст пишется по-русски (Tr::src / Tr::fmt возвращают его как есть, на нём работают проверки и регулярные выражения),
 * а при записи в БД Tr::store() (модели — в beforeSave через Tr::storeAttrs) превращает его в код:
 *
 *   'исследование поставлено на скачивание из PACS'                     → 'study_queued_for_download_from_pacs'
 *   'отправка «a.zip»: новая → принята'  (шаблон «отправка «{name}»: {from} → {to}»)  → 'upload_name_from_to?name=a.zip&from=new&to=accepted'
 *   echo Tr::out($stored);                                              → текст на языке интерфейса
 *
 * Код — латиница, цифры, «_», «.», «-»; параметры — как в query-строке (только «%», «&», «=» и перевод строки экранируются);
 * значение параметра тоже может быть кодом. Соответствие код ↔ русский ключ словаря — common/messages/codes.php
 * (у приложения; создаёт и дополняет tools/gen-codes.py, существующие коды не меняются): [категория словаря => [код => русский ключ]].
 * Русский ключ словаря остаётся источником перевода. Нет файла — кодов нет, Tr::out() переводит текст по словарю как есть.
 *
 * Записи, сделанные до перехода на коды (русский текст), и тексты без кода выводятся как раньше: по ключу словаря
 * или по шаблону «отправка «{name}»: {from} → {to}»; а Tr::store() превращает такой текст в код, если он известен.
 * Словарь по умолчанию — параметр `tr.category` (common/config/params.php, у приложения — app-params.php).
 */
final class Tr
{
    /** @var array<string,array{0:string,1:string[],2:string}[]> «категория|язык» => шаблоны [regex, имена параметров, ключ] */
    private static $patterns = [];
    /** @var array{0:array<string,string>,1:array<string,string>,2:array<string,string>}|null [код => ключ, ключ => код, код => категория] */
    private static $codes;
    /** @var array<string,array{0:string,1:string[],2:string}[]> шаблоны русских ключей, у которых есть код: [regex, имена, код] */
    private static $tplCodes;
    /** @var string[]|null */
    private static $categories;

    /** Пометка русского текста (ключ словаря), который уходит в БД: возвращает его без изменений. Код ему даёт Tr::store() при записи. */
    public static function src(string $ru): string
    {
        return $ru;
    }

    /** Русский текст с подставленными значениями («отправка «{name}»: {from} → {to}» + параметры); в БД из него делает код Tr::store(). */
    public static function fmt(string $ru, array $params): string
    {
        $map = [];
        foreach ($params as $k => $v) {
            $map['{' . $k . '}'] = (string) $v;
        }

        return strtr($ru, $map);
    }

    /**
     * Готовый текст (русский, в т.ч. сообщение исключения) → код: точное совпадение с ключом или с шаблоном «…{param}…».
     * Уже закодированный текст и неизвестный текст возвращаются как есть.
     */
    public static function store(?string $text): ?string
    {
        if ($text === null || $text === '' || self::parse($text) !== null) {
            return $text;
        }
        $code = self::codeOf($text);
        if ($code !== null) {
            return $code;
        }
        foreach (self::templates() as [$regex, $names, $tplCode]) {
            if (preg_match($regex, $text, $m) === 1) {
                $q = [];
                foreach ($names as $i => $name) {
                    $v = $m[$i + 1];
                    $q[] = $name . '=' . strtr(self::codeOf($v) ?? $v, ['%' => '%25', '&' => '%26', '=' => '%3D', "\n" => '%0A', "\r" => '%0D']);
                }

                return $tplCode . '?' . implode('&', $q);
            }
        }

        return $text;
    }

    /** Записать в колонки модели коды вместо русских текстов (вызывается из beforeSave моделей, у которых есть такие колонки). */
    public static function storeAttrs(\yii\db\BaseActiveRecord $model, array $attrs): void
    {
        foreach ($attrs as $a) {
            $v = $model->getAttribute($a);
            if (is_string($v) && $v !== '') {
                $c = self::store($v);
                $size = $model->getTableSchema()->columns[$a]->size ?? null;
                if ($c !== $v && ($size === null || mb_strlen($c) <= $size)) { // не вмещается в колонку — остаётся русский текст
                    $model->setAttribute($a, $c);
                }
            }
        }
    }

    /** Текст — код (с параметрами или без) и такой код известен? */
    public static function isCode(?string $text): bool
    {
        return $text !== null && $text !== '' && self::parse($text) !== null;
    }

    /** Код по русскому ключу или null. */
    public static function codeOf(string $ru): ?string
    {
        return self::codes()[1][$ru] ?? null;
    }

    /** Русский ключ по коду или null. */
    public static function keyOf(string $code): ?string
    {
        return self::codes()[0][$code] ?? null;
    }

    /** «код?a=1&b=2» → [код, ключ, категория, параметры] или null, если это не известный код. */
    private static function parse(string $text): ?array
    {
        if (!preg_match('/^([a-z][a-z0-9_.\-]*)(?:\?(.*))?$/s', $text, $m)) {
            return null;
        }
        $codes = self::codes();
        if (!isset($codes[0][$m[1]])) {
            return null;
        }
        $params = [];
        if (isset($m[2]) && $m[2] !== '') {
            foreach (explode('&', $m[2]) as $pair) {
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $params[$k] = rawurldecode($v);
            }
        }

        return [$m[1], $codes[0][$m[1]], $codes[2][$m[1]] ?? self::defaultCategory(), $params];
    }

    /** @return array{0:array<string,string>,1:array<string,string>,2:array<string,string>} */
    private static function codes(): array
    {
        if (self::$codes !== null) {
            return self::$codes;
        }
        $file = Yii::getAlias('@common/messages/codes.php');
        $byCode = $byKey = $cat = [];
        foreach (is_file($file) ? (array) require $file : [] as $category => $list) {
            foreach ((array) $list as $code => $key) {
                $byCode[$code] = $key;
                $byKey[$key] = $code;
                $cat[$code] = (string) $category;
            }
        }

        return self::$codes = [$byCode, $byKey, $cat];
    }

    private static function templates(): array
    {
        if (self::$tplCodes !== null) {
            return self::$tplCodes;
        }
        $list = [];
        foreach (self::codes()[0] as $code => $key) {
            if (preg_match_all('/\{(\w+)\}/', $key, $names) < 1) {
                continue;
            }
            if (mb_strlen(trim(preg_replace('/\{\w+\}/', '', $key))) < 4) {
                continue; // шаблон почти из одних параметров («{note}: {date}») подошёл бы к любому тексту
            }
            $parts = preg_split('/\{\w+\}/', $key);
            $regex = '/^' . implode('(.+?)', array_map(static fn (string $p): string => preg_quote($p, '/'), $parts)) . '$/us';
            $list[] = [$regex, $names[1], $code, mb_strlen($key)];
        }
        usort($list, static fn (array $a, array $b): int => $b[3] <=> $a[3]);

        return self::$tplCodes = array_map(static fn (array $r): array => [$r[0], $r[1], $r[2]], $list);
    }

    /**
     * Текст, сохранённый в БД (код или старый русский текст), на языке пользователя (или на заданном).
     *
     * @param string|null $category словарь для русских текстов без кода; по умолчанию — параметр `tr.category`
     * @param string|null $lang     язык результата; по умолчанию — язык приложения
     */
    public static function out(?string $stored, ?string $category = null, ?string $lang = null): string
    {
        $category = $category ?? self::defaultCategory();
        $text = (string) $stored;
        $lang = $lang ?? (string) Yii::$app->language;
        if ($text === '') {
            return $text;
        }
        if (($p = self::parse($text)) !== null) {
            [, $key, $cat, $params] = $p;
            foreach ($params as $k => $v) {
                $params[$k] = self::out($v, $cat, $lang);
            }
            if ($lang === 'ru-RU') {
                $map = [];
                foreach ($params as $k => $v) {
                    $map['{' . $k . '}'] = $v;
                }

                return strtr($key, $map);
            }

            // ключ может быть только в другом словаре (например, текст одной стороны показан на другой): ищем во всех словарях кодов
            foreach (array_unique([$cat, ...self::categories()]) as $c) {
                if (self::hasMessage($c, $key, $lang)) {
                    return Yii::t($c, $key, $params, $lang);
                }
            }

            return Yii::t($cat, $key, $params, $lang);
        }
        if ($lang === 'ru-RU') {
            return $text;
        }
        $exact = Yii::t($category, $text, [], $lang);
        if ($exact !== $text) {
            return $exact;
        }
        foreach (self::patterns($category, $lang) as [$regex, $names, $key]) {
            if (preg_match($regex, $text, $m) === 1) {
                $params = [];
                foreach ($names as $i => $name) {
                    $params[$name] = self::out($m[$i + 1], $category, $lang);
                }

                return Yii::t($category, $key, $params, $lang);
            }
        }

        return $text;
    }

    /** @return string[] категории словарей из codes.php */
    private static function categories(): array
    {
        return self::$categories ??= array_values(array_unique(self::codes()[2]));
    }

    /** Словарь по умолчанию (параметр `tr.category`). */
    private static function defaultCategory(): string
    {
        return (string) (Yii::$app->params['tr.category'] ?? 'app');
    }

    /** Есть ли у ключа перевод в словаре категории. */
    private static function hasMessage(string $category, string $key, string $lang): bool
    {
        try {
            $src = Yii::$app->i18n->getMessageSource($category);

            return $src->translate($category, $key, $lang) !== false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Шаблоны словаря (ключи с {параметрами}) в виде регулярных выражений; длинные раньше коротких. */
    private static function patterns(string $category, string $lang): array
    {
        $id = $category . '|' . $lang;
        if (isset(self::$patterns[$id])) {
            return self::$patterns[$id];
        }
        $file = Yii::getAlias('@common/messages/' . $lang . '/' . $category . '.php');
        if (!is_file($file)) { // словарь основы (app) лежит в основе
            $file = Yii::getAlias('@core-pkg/common/messages/' . $lang . '/' . $category . '.php');
        }
        $list = [];
        foreach (is_file($file) ? (array) require $file : [] as $key => $_) {
            if (preg_match_all('/\{(\w+)\}/', (string) $key, $names) < 1) {
                continue;
            }
            $parts = preg_split('/\{\w+\}/', (string) $key);
            $regex = '/^' . implode('(.+?)', array_map(static fn (string $p): string => preg_quote($p, '/'), $parts)) . '$/us';
            $list[] = [$regex, $names[1], (string) $key, mb_strlen((string) $key)];
        }
        usort($list, static fn (array $a, array $b): int => $b[3] <=> $a[3]);

        return self::$patterns[$id] = array_map(static fn (array $r): array => [$r[0], $r[1], $r[2]], $list);
    }
}
