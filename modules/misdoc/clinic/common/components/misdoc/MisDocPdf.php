<?php

declare(strict_types=1);

namespace common\components\misdoc;

use Yii;

/**
 * HTML документа МИС → PDF «как на почту» (spec/MIS-DOCS.md): dompdf, страница и поля из настроек шаблона (DocLayout), вёрстка МИС (обычно 800 px)
 * уменьшается целиком до ширины страницы, колонтитулы МИС (шапка вверху каждой/первой страницы, подвал внизу каждой страницы или после текста),
 * «Сторінка N з M», левые тексты колонтитулов. Шрифты — те же, что в МИС (common/fonts: Times New Roman, Tahoma, Arial, Calibri, Microsoft Sans Serif, Helios).
 */
final class MisDocPdf
{
    /** Семейство (как в HTML/стилях МИС, в нижнем регистре) => [обычный, жирный, курсив, жирный курсив] (файлы в common/fonts). */
    public const FONTS = [
        'times new roman' => ['times', 'timesbd', 'timesi', 'timesbi'],
        'tahoma' => ['tahoma', 'tahomabd', 'tahoma', 'tahomabd'],
        'arial' => ['arial', 'arialbd', 'ariali', 'arialbi'],
        'arial narrow' => ['arialn', 'arialnb', 'arialni', 'arialnbi'],
        'calibri' => ['calibri', 'calibrib', 'calibrii', 'calibriz'],
        'calibri light' => ['calibril', 'calibrib', 'calibrili', 'calibriz'],
        'microsoft sans serif' => ['micross', 'arialbd', 'ariali', 'arialbi'],
        'heliosc' => ['heliosc', 'heliosc_bold', 'heliosc', 'heliosc_bolditalic'],
        'helios' => ['heliosc', 'heliosc_bold', 'heliosc', 'heliosc_bolditalic'],
        'helioscondc' => ['helioscondc', 'helioscondc', 'helioscondc', 'helioscondc'],
        'serif' => ['times', 'timesbd', 'timesi', 'timesbi'],
        'sans-serif' => ['arial', 'arialbd', 'ariali', 'arialbi'],
    ];

    /** Поле МИС → мм в PDF (сверено с письмами: поле 10 — 10 мм до края body, ещё 8 px — отступ body самой вёрстки МИС). */
    public static function mm(int $misMargin): float
    {
        return max(0.0, (float) $misMargin);
    }

    public static function fontsDir(): string
    {
        return Yii::getAlias('@common/fonts');
    }

    /** @return string[] семейства из HTML (font-family, font: …, <font face>), которых нет среди шрифтов модуля */
    public static function missingFonts(string $html): array
    {
        $names = [];
        if (preg_match_all('/font-family\s*:\s*([^;"}]+)/i', $html, $m)) {
            foreach ($m[1] as $list) {
                foreach (explode(',', $list) as $n) {
                    $names[] = $n;
                }
            }
        }
        if (preg_match_all("/\\bfont\\s*:[^;\"}]*?\\d(?:pt|px|em|%)\\s+'([^']+)'/i", self::quoteFonts($html), $m)) {
            foreach ($m[1] as $n) {
                $names[] = $n;
            }
        }
        if (preg_match_all('/<font[^>]*\sface\s*=\s*["\']?([^"\'>]+)/i', $html, $m)) {
            foreach ($m[1] as $list) {
                foreach (explode(',', $list) as $n) {
                    $names[] = $n;
                }
            }
        }
        $out = [];
        foreach ($names as $n) {
            $n = mb_strtolower(trim(str_ireplace('!important', '', $n), " \t'\""));
            if ($n !== '' && !isset(self::FONTS[$n]) && !in_array($n, ['inherit', 'initial', 'monospace', 'dejavu sans'], true)) {
                $out[$n] = true;
            }
        }

        return array_keys($out);
    }

    /**
     * @param string|null $header HTML шапки (null — без шапки)
     * @param string|null $footer HTML подвала
     */
    public static function render(string $html, DocLayout $l, ?string $header = null, ?string $footer = null): string
    {
        [$pw, $ph] = self::paperPt($l);
        [$ml, $mt, $mr, $mb] = array_map(static fn ($v) => self::mm((int) $v) * 72 / 25.4, $l->margins);
        // сверху и снизу у МИС меньше (первая строка вёрстки уже с отступом): 10 → ~6,7 мм (сверено с письмами)
        $mt = max(0.0, $mt - 3.3 * 72 / 25.4);
        $mb = max(0.0, $mb - 3.3 * 72 / 25.4);
        $contentPt = $pw - $ml - $mr;
        // ширина вёрстки + отступы body (8 px с каждой стороны) — во всю ширину страницы между полями, как «Розтягнути до розмірів сторінки»
        $dpi = (int) round(($l->width + 17) * 72 / $contentPt);
        $header = $header !== null && trim(strip_tags($header, '<img>')) !== '' ? self::inner(self::prepare($header)) : null;
        $footer = $footer !== null && trim(strip_tags($footer, '<img>')) !== '' ? self::inner(self::prepare($footer)) : null;
        $hh = $header !== null && $l->headerEvery ? self::measure($header, $contentPt, $dpi) : 0.0;
        $fh = $footer !== null && $l->footerEvery ? self::measure($footer, $contentPt, $dpi) : 0.0;

        $css = '@page { margin: ' . self::n($mt + $hh) . 'pt ' . self::n($mr) . 'pt ' . self::n($mb + $fh) . 'pt ' . self::n($ml) . 'pt; }'
            . ' td, div, span { white-space: normal !important; overflow-wrap: anywhere; }'
            . ' table { table-layout: auto !important; } table.table-with-border > tbody > tr > td, table.table-with-border > tr > td { border: 1px solid rgb(105, 105, 105); }'
            . ' .misdoc-h { position: fixed; left: 0; right: 0; top: -' . self::n($hh) . 'pt; height: ' . self::n($hh) . 'pt; overflow: hidden; }'
            . ' .misdoc-f { position: fixed; left: 0; right: 0; bottom: -' . self::n($fh) . 'pt; height: ' . self::n($fh) . 'pt; overflow: hidden; }';
        $body = self::prepare($html);
        $fixed = ($footer !== null && $l->footerEvery ? '<div class="misdoc-f">' . $footer . '</div>' : '')
            . ($header !== null && $l->headerEvery ? '<div class="misdoc-h">' . $header . '</div>' : '');
        $top = $header !== null && !$l->headerEvery ? '<div class="misdoc-top">' . $header . '</div>' : '';
        $end = $footer !== null && !$l->footerEvery ? '<div class="misdoc-end">' . $footer . '</div>' : '';
        $body = stripos($body, '</head>') !== false ? str_ireplace('</head>', '<style>' . $css . '</style></head>', $body) : '<style>' . $css . '</style>' . $body;
        if (preg_match('#<body[^>]*>#i', $body, $bm, PREG_OFFSET_CAPTURE)) {
            $at = $bm[0][1] + strlen($bm[0][0]);
            $body = substr($body, 0, $at) . $fixed . $top . substr($body, $at); // fixed-блоки первыми — dompdf повторяет их на каждой странице
            $body = stripos($body, '</body>') !== false ? str_ireplace('</body>', $end . '</body>', $body) : $body . $end;
        } else {
            $body = $fixed . $top . $body . $end;
        }

        $d = self::dompdf($dpi);
        $d->setPaper([0, 0, $pw, $ph]);
        $d->loadHtml($body, 'UTF-8');
        $d->render();
        $fm = $d->getFontMetrics();
        $font = $fm->getFont('times new roman') ?? $fm->getFont('serif');
        $num = $l->pageNumbers;
        $first = $l->firstPage;
        $lh = $l->leftHeader;
        $lf = $l->leftFooter;
        $d->getCanvas()->page_script(static function (int $page, int $count, $canvas) use ($font, $num, $first, $lh, $lf, $pw, $ph, $ml, $mr, $mt, $mb) {
            if ($page === 1 && !$first) {
                return;
            }
            $size = 9.5;
            if ($lh !== '') {
                $canvas->text($ml, 14, $lh, $font, $size, [0, 0, 0]);
            }
            if ($lf !== '') {
                $canvas->text($ml, $ph - 12, $lf, $font, $size, [0, 0, 0]);
            }
            if ($num) {
                $t = 'Сторінка ' . $page . ' з ' . $count;
                $w = $canvas->get_text_width($t, $font, 10);
                $canvas->text($pw - $mr - $w, $ph - 12, $t, $font, 10, [0, 0, 0]); // как у МИС: справа внизу, у самого края
            }
        });

        return (string) $d->output();
    }

    /** Безопасная для показа копия HTML: без скриптов, обработчиков событий, внешних ссылок на ресурсы. */
    public static function clean(string $html): string
    {
        $html = (string) preg_replace('#<(script|iframe|object|embed)\b.*?(</\1>|$)#is', '', $html);
        $html = (string) preg_replace('/\son[a-z]+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);

        return (string) preg_replace('/\b(src|href)\s*=\s*(["\'])\s*(?:https?:|\/\/|javascript:)[^"\']*\2/i', '$1=$2#$2', $html);
    }

    /** Имя файла как у МИС: «<ФИО> - <название>_<DocumentID>_<дд.мм.гггг>_<чч.мм.сс>.pdf» (пробелы и знаки → «_»). */
    public static function fileName(string $patient, string $title, int $docId, ?int $at = null): string
    {
        $at ??= time();
        $safe = static fn (string $s) => trim((string) preg_replace('/[^\p{L}\p{N}.-]+/u', '_', $s), '_');
        $name = $safe($patient) !== '' ? $safe($patient) . '_-_' . $safe($title) : $safe($title);

        return mb_substr($name !== '' ? $name : 'mis', 0, 150) . '_' . $docId . '_' . date('d.m.Y_H.i.s', $at) . '.pdf';
    }

    private static function prepare(string $html): string
    {
        return self::widthsToCss(self::ptToPx(self::quoteFonts(self::clean($html))));
    }

    /** «font: bold 12pt Microsoft Sans Serif» (МИС пишет семейство без кавычек) → семейство в кавычках: иначе dompdf его не узнаёт. */
    public static function quoteFonts(string $html): string
    {
        return (string) preg_replace_callback('/(\bfont\s*:\s*[^;"}]*?\d+(?:\.\d+)?(?:pt|px|em|%)(?:\s*\/\s*[\d.]+\w*)?\s+)([A-Za-z][^;"}]*?)(\s*[;"}])/i', static function ($m) {
            $fam = trim($m[2]);
            if ($fam === '' || str_contains($fam, "'") || str_contains($fam, ',')) {
                return $m[0];
            }

            return $m[1] . "'" . $fam . "'" . $m[3];
        }, $html);
    }

    private static function inner(string $h): string
    {
        // стили из <head> колонтитула сохраняются, тело — без <html>/<body>
        $styles = preg_match('#<head\b.*?</head>#is', $h, $hm) && preg_match_all('#<style\b[^>]*>.*?</style>#is', $hm[0], $sm) ? implode('', $sm[0]) : '';
        $h = preg_match('#<body[^>]*>(.*)</body>#is', $h, $m) ? $m[1] : $h;

        return $styles . $h;
    }

    /** Высота колонтитула (pt) при ширине содержимого страницы: отдельная отрисовка на высокой странице. */
    private static function measure(string $html, float $widthPt, int $dpi): float
    {
        $d = self::dompdf($dpi);
        $d->setPaper([0, 0, $widthPt, 3000]);
        $d->loadHtml('<html><head><style>@page { margin: 0; } body { margin: 0; } td, div, span { white-space: normal !important; } table { table-layout: auto !important; }</style></head><body>' . $html . '</body></html>', 'UTF-8');
        $max = 0.0;
        // после render() дерево кадров уже освобождено — нижняя граница собирается по ходу отрисовки
        $d->setCallbacks(['misdoc-measure' => ['event' => 'end_frame', 'f' => static function ($frame) use (&$max) {
            if (in_array($frame->get_node()->nodeName, ['html', 'body', '#document'], true)) {
                return;
            }
            $p = $frame->get_position();
            $bottom = (float) $p[1] + (float) $frame->get_margin_height();
            if ($bottom > $max && $bottom < 3000) {
                $max = $bottom;
            }
        }]]);
        $d->render();

        return $max > 0 ? ceil($max) + 2 : 0.0;
    }

    private static function dompdf(int $dpi): \Dompdf\Dompdf
    {
        $dir = Yii::getAlias('@runtime') . '/misdoc-fonts';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $opts = new \Dompdf\Options();
        $opts->set('isRemoteEnabled', false);
        $opts->set('isPhpEnabled', false);
        $opts->set('isFontSubsettingEnabled', true);
        $opts->set('defaultFont', 'times new roman');
        $opts->set('dpi', $dpi);
        $opts->set('chroot', [self::fontsDir(), $dir, sys_get_temp_dir()]);
        $opts->set('fontDir', $dir);
        $opts->set('fontCache', $dir);
        $opts->set('tempDir', sys_get_temp_dir());
        $d = new \Dompdf\Dompdf($opts);
        self::registerFonts($d->getFontMetrics());

        return $d;
    }

    /** Шрифты МИС — один раз в каталог шрифтов dompdf (runtime/misdoc-fonts; метрики строятся при первой регистрации). */
    private static function registerFonts(\Dompdf\FontMetrics $fm): void
    {
        $families = $fm->getFontFamilies();
        $styles = [['normal', 'normal', 'normal'], ['bold', 'normal', 'bold'], ['normal', 'italic', 'italic'], ['bold', 'italic', 'bold_italic']];
        foreach (self::FONTS as $family => $files) {
            foreach ($styles as $i => [$weight, $style, $key]) {
                if (isset($families[$family][$key]) && is_file($families[$family][$key] . '.ufm')) {
                    continue;
                }
                $file = self::fontsDir() . '/' . $files[$i] . '.ttf';
                if (is_file($file)) {
                    $fm->registerFont(['family' => $family, 'weight' => $weight, 'style' => $style], $file);
                }
            }
        }
    }

    /** @return array{0: float, 1: float} размер страницы в pt */
    private static function paperPt(DocLayout $l): array
    {
        $mm = ['A4' => [210, 297], 'A5' => [148, 210], 'A3' => [297, 420], 'LETTER' => [215.9, 279.4]][$l->paper] ?? [210, 297];
        $w = $mm[0] * 72 / 25.4;
        $h = $mm[1] * 72 / 25.4;

        return $l->orientation === 'landscape' ? [$h, $w] : [$w, $h];
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') ?: '0';
    }

    /**
     * width="199" / height="25" у ячеек и строк → style …px: dompdf атрибут без единиц ширины игнорирует, а высоту считает в pt
     * (строки становятся выше, чем в МИС).
     */
    public static function widthsToCss(string $html): string
    {
        foreach (['width', 'height'] as $attr) {
            $html = (string) preg_replace_callback('/<(td|tr|th)\b([^>]*?)\s' . $attr . '="(\d+(?:\.\d+)?)(?:px)?"([^>]*)>/i', static function ($m) use ($attr) {
                $attrs = $m[2] . $m[4];
                if (preg_match('/\sstyle="([^"]*)"/i', $attrs, $st)) {
                    return '<' . $m[1] . str_replace($st[0], ' style="' . $attr . ':' . $m[3] . 'px;' . $st[1] . '"', $attrs) . '>';
                }

                return '<' . $m[1] . $attrs . ' style="' . $attr . ':' . $m[3] . 'px">';
            }, $html);
        }

        return $html;
    }

    /** Размеры в pt → px (1pt = 4/3 px, как в браузере МИС): тогда они уменьшаются вместе с вёрсткой. */
    public static function ptToPx(string $html): string
    {
        return (string) preg_replace_callback('/(\d+(?:\.\d+)?)pt\b/i', static fn ($m) => rtrim(rtrim(number_format((float) $m[1] * 4 / 3, 2, '.', ''), '0'), '.') . 'px', $html);
    }
}
