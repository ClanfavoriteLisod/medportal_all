<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\i18n\PortalLang;
use Yii;
use yii\helpers\HtmlPurifier;
use yii\helpers\Markdown;

/**
 * Текст инструкции для пациента (настройки guide.*, на портал приходят снимком настроек): заголовок, страницы и блок помощи на языке пациента.
 * Текст — Markdown; строка «===» делит его на печатные страницы; {portal} — адрес портала. HTML проходит через HtmlPurifier: текст пишет
 * сотрудник в backend, но страница открыта пациентам, поэтому скрипты и чужие атрибуты не пропускаются.
 */
final class Guide
{
    /** Языки инструкции: код языка портала → суффикс настроек. */
    public const LANGS = ['uk-UA' => 'uk', 'ru-RU' => 'ru', 'en-US' => 'en'];

    public static function title(string $lang): string
    {
        return trim((string) Yii::$app->settings->get('guide.title_' . self::suffix($lang)));
    }

    /** Markdown текста с подставленным адресом портала. */
    public static function markdown(string $lang, string $portalUrl): string
    {
        return str_replace('{portal}', $portalUrl, str_replace("\r\n", "\n", (string) Yii::$app->settings->get('guide.text_' . self::suffix($lang))));
    }

    /** @return string[] HTML страниц (деление строкой «===»); пустые страницы отбрасываются */
    public static function pages(string $lang, string $portalUrl): array
    {
        $out = [];
        foreach (preg_split('/^[ \t]*={3,}[ \t]*$/m', self::markdown($lang, $portalUrl)) ?: [] as $part) {
            if (trim($part) !== '') {
                $out[] = self::html($part);
            }
        }

        return $out;
    }

    /** HTML блока «Если что-то не получается» (пусто — блока нет). */
    public static function help(string $lang, string $portalUrl): string
    {
        $md = trim(str_replace('{portal}', $portalUrl, (string) Yii::$app->settings->get('guide.help_' . self::suffix($lang))));

        return $md === '' ? '' : self::html($md);
    }

    /** Markdown → безопасный HTML (заголовки, списки, выделение, ссылки, таблицы). */
    public static function html(string $md): string
    {
        return trim(HtmlPurifier::process(Markdown::process($md, 'gfm'), static function ($config): void {
            $config->set('HTML.Allowed', 'h1,h2,h3,h4,p,br,hr,strong,b,em,i,u,s,del,ol[start],ul,li,blockquote,code,pre,a[href|title],table,thead,tbody,tr,th,td');
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
            $config->set('Attr.EnableID', false);
        }));
    }

    /** Код языка портала (uk-UA, ru-RU, en-US) для любого написания; неизвестный — язык по умолчанию. */
    public static function lang(?string $lang): string
    {
        return PortalLang::normalize($lang) ?? PortalLang::DEFAULT;
    }

    private static function suffix(string $lang): string
    {
        return self::LANGS[self::lang($lang)] ?? 'uk';
    }
}
