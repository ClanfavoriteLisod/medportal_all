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

    /** Markdown текста: блоки по условиям, номера разделов, адрес портала. */
    public static function markdown(string $lang, string $portalUrl): string
    {
        $md = str_replace("\r\n", "\n", (string) Yii::$app->settings->get('guide.text_' . self::suffix($lang)));

        return str_replace('{portal}', $portalUrl, self::number(self::conditional($md)));
    }

    /**
     * Блоки `[[метка]] … [[/метка]]` (строки целиком): условие не выполнено — блок вырезается, выполнено или метка неизвестна — остаётся
     * без строк-меток. Условия — точка guide.condition (GuideCondition) модулей.
     */
    public static function conditional(string $md): string
    {
        return (string) preg_replace_callback('/^[ \t]*\[\[([a-z][a-z0-9_-]*)\]\][ \t]*\n(.*?)^[ \t]*\[\[\/\1\]\][ \t]*$\n?/ms', static function (array $m): string {
            $c = self::conditions()[$m[1]] ?? null;

            return $c === null || $c->active() ? $m[2] : '';
        }, $md);
    }

    /** Разделы `## ` нумеруются по порядку (номер в тексте, если он есть, заменяется): выключенный блок не оставляет дыр в нумерации. */
    public static function number(string $md): string
    {
        $n = 0;

        return (string) preg_replace_callback('/^##[ \t]+(?:\d+[.)][ \t]*)?(?=\S)/m', static function () use (&$n): string {
            return '## ' . (++$n) . '. ';
        }, $md);
    }

    /** @var array<string,GuideCondition>|null */
    private static ?array $conditions = null;

    /** @return array<string,GuideCondition> метка => условие (модуль-источник может быть выключен — тогда условие само ответит «нет») */
    public static function conditions(): array
    {
        if (self::$conditions === null) {
            self::$conditions = [];
            foreach (\common\modules\ModuleRegistry::extensions(GuideCondition::POINT) as $key => $ext) {
                if (is_subclass_of($ext['class'], GuideCondition::class)) {
                    self::$conditions[$key] = new $ext['class']();
                }
            }
        }

        return self::$conditions;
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
