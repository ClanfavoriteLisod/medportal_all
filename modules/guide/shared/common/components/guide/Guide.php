<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\i18n\PortalLang;
use Yii;
use yii\helpers\HtmlPurifier;
use yii\helpers\Markdown;

/**
 * Инструкция для пациента: страница портала из конструктора (web) и прежний текст из настроек guide.* (заголовок, страницы, блок помощи) —
 * пока клиника не прислала страницу конструктора; условия блоков (точка guide.condition).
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

    /**
     * Метки блоков в сохранённом тексте (его правили в backend до появления меток): каждый блок текста по умолчанию `[[метка]] ## Раздел … [[/метка]]`,
     * которого нет в сохранённом, ищется там по заголовку раздела (без номера, регистр не важен) и обрамляется метками — до следующего `## `, `===` или конца.
     * Раздел с таким заголовком не найден — блок пропускается. null — менять нечего.
     */
    public static function addTags(string $stored, string $default): ?string
    {
        $text = str_replace("\r\n", "\n", $stored);
        $norm = static fn (string $h): string => mb_strtolower(trim((string) preg_replace('/^\d+[.)]\s*/u', '', trim($h))));
        preg_match_all('/^[ \t]*\[\[([a-z][a-z0-9_-]*)\]\][ \t]*\n(.*?)^[ \t]*\[\[\/\1\]\]/ms', str_replace("\r\n", "\n", $default), $blocks, PREG_SET_ORDER);
        $changed = false;
        foreach ($blocks as [, $tag, $body]) {
            if (str_contains($text, '[[' . $tag . ']]') || preg_match('/^##[ \t]+(.+)$/m', $body, $h) !== 1) {
                continue;
            }
            $want = $norm($h[1]);
            $lines = explode("\n", $text);
            $start = null;
            foreach ($lines as $i => $line) {
                if (preg_match('/^##[ \t]+(.+)$/', $line, $m) === 1 && $norm($m[1]) === $want) {
                    $start = $i;
                    break;
                }
            }
            if ($start === null) {
                continue;
            }
            $end = count($lines);
            for ($i = $start + 1; $i < count($lines); $i++) {
                if (preg_match('/^(##[ \t]|===\s*$)/', $lines[$i]) === 1) {
                    $end = $i;
                    break;
                }
            }
            while ($end > $start + 1 && trim($lines[$end - 1]) === '') {
                $end--;
            }
            array_splice($lines, $end, 0, ['[[/' . $tag . ']]']);
            array_splice($lines, $start, 0, ['[[' . $tag . ']]']);
            $text = implode("\n", $lines);
            $changed = true;
        }

        return $changed ? $text : null;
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

    /**
     * Страница портала из конструктора (настройка guide.web_<язык>, её собирает клиника — GuideDoc): JSON {title, html, css}; блоки
     * data-tpl-if="условие" остаются, только если условие выполнено (флаги — guide.condition: модули клиники; web — да, print и mail — нет).
     * null — клиника страницу ещё не присылала (прежний текст guide.text_*).
     *
     * @return array{title:string,html:string,css:string}|null
     */
    public static function web(string $lang): ?array
    {
        $d = json_decode((string) Yii::$app->settings->get('guide.web_' . self::suffix($lang)), true);
        if (!is_array($d) || !is_string($d['html'] ?? null) || $d['html'] === '') {
            return null;
        }
        $flags = array_map(static fn (GuideCondition $c): bool => $c->active(), self::conditions()) + ['web' => true, 'print' => false, 'mail' => false];
        $html = $d['html'];
        if (str_contains($html, 'data-tpl-if')) {
            $dom = new \DOMDocument();
            libxml_use_internal_errors(true);
            $dom->loadHTML('<?xml encoding="utf-8"?><div id="tpl-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            libxml_clear_errors();
            foreach (iterator_to_array((new \DOMXPath($dom))->query('//*[@data-tpl-if]')) as $node) {
                if ($node->parentNode !== null && !self::test((string) $node->getAttribute('data-tpl-if'), $flags)) {
                    $node->parentNode->removeChild($node);
                }
            }
            $root = $dom->getElementById('tpl-root') ?? $dom->documentElement;
            $html = '';
            foreach ($root->childNodes as $child) {
                $html .= $dom->saveHTML($child);
            }
        }

        return ['title' => (string) ($d['title'] ?? ''), 'html' => $html, 'css' => (string) ($d['css'] ?? '')];
    }

    /** Условие блока: `a`, `!a`, `a | b` (любое), `a & b` (оба); неизвестное имя — нет (как в конструкторе, TplExpr). */
    public static function test(string $expr, array $flags): bool
    {
        if (trim($expr) === '') {
            return true;
        }
        foreach (explode('|', $expr) as $or) {
            $all = true;
            foreach (explode('&', $or) as $term) {
                $term = trim($term);
                $name = trim(ltrim($term, '!'));
                if ($name !== '') {
                    $all = $all && ((bool) ($flags[$name] ?? false) !== str_starts_with($term, '!'));
                }
            }
            if ($all) {
                return true;
            }
        }

        return false;
    }

    /** HTML блока «Если что-то не получается» (пусто — блока нет). */
    public static function help(string $lang, string $portalUrl): string
    {
        return self::helpHtml((string) Yii::$app->settings->get('guide.help_' . self::suffix($lang)), $portalUrl);
    }

    /** HTML блока помощи из текста (редактор показывает ещё не сохранённый). */
    public static function helpHtml(string $md, string $portalUrl): string
    {
        $md = trim(str_replace('{portal}', $portalUrl, str_replace("\r\n", "\n", $md)));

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
