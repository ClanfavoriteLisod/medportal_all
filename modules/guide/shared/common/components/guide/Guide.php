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
     * Предпросмотр редактора (backend): страницы из переданного текста (ещё не сохранённого). $all — показать и блоки выключенных модулей:
     * каждый блок в рамке `gd-cond` с подписью условия (выключен — `gd-off`); иначе — как увидит пациент сейчас.
     *
     * @return array{pages: string[], warnings: string[]}
     */
    public static function preview(string $md, string $portalUrl, bool $all): array
    {
        $md = str_replace("\r\n", "\n", $md);
        $warnings = self::checkTags($md);
        if ($all) {
            $md = (string) preg_replace_callback('/^[ \t]*\[\[(\/?)([a-z][a-z0-9_-]*)\]\][ \t]*$/m', static fn (array $m): string => "\n\n" . ($m[1] === '/' ? 'GDCONDEND' : 'GDCONDSTART' . $m[2]) . "\n\n", $md);
        } else {
            $md = self::conditional($md);
        }
        $md = str_replace('{portal}', $portalUrl, self::number($md));
        $pages = [];
        $open = [];
        foreach (preg_split('/^[ \t]*={3,}[ \t]*$/m', $md) ?: [] as $part) {
            if (trim($part) === '') {
                continue;
            }
            $html = implode('', array_map(static fn (string $t): string => self::condOpen($t), $open)) . self::html($part);
            $html = (string) preg_replace_callback('#<p>GDCOND(START([a-z0-9_-]+)|END)</p>#', static function (array $m) use (&$open): string {
                if ($m[1] === 'END') {
                    if ($open === []) {
                        return '';
                    }
                    array_pop($open);

                    return '</div>';
                }
                $open[] = $m[2];

                return self::condOpen($m[2]);
            }, $html);
            $pages[] = $html . str_repeat('</div>', count($open));
        }

        return ['pages' => $pages, 'warnings' => $warnings];
    }

    /** @return string[] ошибки меток блоков: незакрытая, лишняя закрывающая, неизвестная метка */
    public static function checkTags(string $md): array
    {
        $out = [];
        $stack = [];
        $known = self::conditions();
        preg_match_all('/^[ \t]*\[\[(\/?)([a-z][a-z0-9_-]*)\]\][ \t]*$/m', str_replace("\r\n", "\n", $md), $tags, PREG_SET_ORDER);
        foreach ($tags as [, $close, $tag]) {
            if ($close === '') {
                if (!isset($known[$tag])) {
                    $out[] = 'Неизвестная метка [[' . $tag . ']] — блок будет виден всегда. Метки: ' . implode(', ', array_map(static fn ($k) => '[[' . $k . ']]', array_keys($known))) . '.';
                }
                $stack[] = $tag;
            } elseif ($stack !== [] && end($stack) === $tag) {
                array_pop($stack);
            } else {
                $out[] = 'Лишняя закрывающая метка [[/' . $tag . ']] — нет открывающей [[' . $tag . ']] перед ней.';
            }
        }
        foreach ($stack as $tag) {
            $out[] = 'Метка [[' . $tag . ']] не закрыта: в конце блока нужна строка [[/' . $tag . ']] — без неё блок не работает.';
        }
        if (preg_match('/\S[ \t]*\[\[\/?[a-z][a-z0-9_-]*\]\]|\[\[\/?[a-z][a-z0-9_-]*\]\][ \t]*\S/', $md) === 1) {
            $out[] = 'Метка блока должна стоять одна на своей строке — внутри строки она не работает.';
        }

        return array_values(array_unique($out));
    }

    private static function condOpen(string $tag): string
    {
        $c = self::conditions()[$tag] ?? null;
        $label = $c === null ? 'неизвестная метка [[' . $tag . ']] — видно всегда' : 'только если ' . $c->label() . ($c->active() ? ' — сейчас да' : ' — сейчас нет: пациент этого не увидит');

        return '<div class="gd-cond' . ($c !== null && !$c->active() ? ' gd-off' : '') . '"><div class="gd-cond-label">' . \yii\helpers\Html::encode($label) . '</div>';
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
