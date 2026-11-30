<?php
// namespace common\components\i18n

namespace common\components\i18n;

use Yii;

/**
 * Языки, на которых пациент видит портал, письма и SMS: украинский (по умолчанию), русский и английский.
 * Тексты для пациента — словарь `portal` (common/messages/<язык>/portal.php): ключ — русский текст, значение — перевод;
 * для русского словаря нет, ключ и есть текст. Язык пациента хранится в patient.language (портал и клиника).
 *
 *   PortalLang::t(ключ)                                        // на языке текущего запроса (портал)
 *   PortalLang::t(ключ, [параметры], $lang)    // на заданном языке (письмо, SMS)
 */
final class PortalLang
{
    public const DEFAULT = 'uk-UA';

    /** @var array<string,string> код языка => название на нём самом */
    public const LANGS = ['uk-UA' => 'Українська', 'ru-RU' => 'Русский', 'en-US' => 'English'];

    /** Допустимый код языка или null: принимает «uk», «uk-UA», «ru», «en» и т.п. */
    public static function normalize(?string $value): ?string
    {
        $v = strtolower(trim((string) $value));
        if ($v === '') {
            return null;
        }
        foreach (self::LANGS as $code => $_) {
            if ($v === strtolower($code) || $v === substr($code, 0, 2)) {
                return $code;
            }
        }

        return null;
    }

    /** Язык пациента для письма и SMS: сохранённый или язык по умолчанию. */
    public static function of(?string $stored): string
    {
        return self::normalize($stored) ?? self::DEFAULT;
    }

    /** Двухбуквенный код для `<html lang>`: uk, ru, en. */
    public static function short(?string $code = null): string
    {
        return substr(self::normalize($code ?? (string) Yii::$app->language) ?? self::DEFAULT, 0, 2);
    }

    /** Перевод текста для пациента (русский ключ → язык). */
    public static function t(string $ru, array $params = [], ?string $lang = null): string
    {
        return Yii::t('portal', $ru, $params, $lang ?? (string) Yii::$app->language);
    }

    /**
     * Переводы ключей для JS-файла страницы: `{ключ: перевод}` на языке запроса.
     *
     * @param string[] $keys
     * @param string   $category словарь: `portal` (пациент) или `medadmin` (кабинет мед.администратора)
     * @return array<string,string>
     */
    public static function dictFor(array $keys, string $category = 'portal'): array
    {
        $out = [];
        foreach ($keys as $k) {
            $out[$k] = Yii::t($category, $k, [], (string) Yii::$app->language);
        }

        return $out;
    }

    /** Ключи, которые JS-файл берёт через pt('Ключ') (или mt('Ключ') — словарь кабинета): одинарные кавычки. */
    public static function scriptKeys(string $source, string $fn = 'pt'): array
    {
        if (preg_match_all("/\\b" . $fn . "\\(\\s*'((?:[^'\\\\]|\\\\.)*)'/u", $source, $m) < 1) {
            return [];
        }

        return array_values(array_unique(array_map(static fn (string $s): string => preg_replace("/\\\\(['\\\\])/", '$1', $s), $m[1])));
    }
}
