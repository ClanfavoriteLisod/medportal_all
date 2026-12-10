<?php

declare(strict_types=1);

namespace common\components\misdoc;

use Yii;

/**
 * HTML документа МИС → PDF «как на почту» (spec/MIS-DOCS.md): dompdf, страница и поля из настроек шаблона (DocLayout), вёрстка МИС (обычно 800 px)
 * уменьшается целиком до ширины страницы, колонтитулы МИС (шапка вверху каждой/первой страницы, подвал внизу каждой страницы или после текста),
 * «Сторінка N з M», левые тексты колонтитулов. Шрифты — те же, что в МИС (common/fonts: Times New Roman, Tahoma, Arial, Calibri, Verdana, Microsoft Sans Serif, Helios).
 */
final class MisDocPdf
{
    /** Семейство (как в HTML/стилях МИС, в нижнем регистре) => [обычный, жирный, курсив, жирный курсив] (файлы в common/fonts). */
    public const FONT_HEIGHT_RATIO = 0.94;

    public const FONTS = [
        'times new roman' => ['times', 'timesbd', 'timesi', 'timesbi'],
        'tahoma' => ['tahoma', 'tahomabd', 'tahoma', 'tahomabd'],
        'arial' => ['arial', 'arialbd', 'ariali', 'arialbi'],
        'arial narrow' => ['arialn', 'arialnb', 'arialni', 'arialnbi'],
        'calibri' => ['calibri', 'calibrib', 'calibrii', 'calibriz'],
        'calibri light' => ['calibril', 'calibrib', 'calibrili', 'calibriz'],
        'microsoft sans serif' => ['micross', 'arialbd', 'ariali', 'arialbi'],
        'verdana' => ['verdana', 'verdanab', 'verdanai', 'verdanaz'],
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
        // ширина вёрстки + отступы body (8 px с каждой стороны) — во всю ширину страницы между полями, как «Розтягнути до розмірів сторінки».
        // МИС растягивает по ширине самого документа (шаблон 720 px — так же во всю ширину), ширина из настроек — если в документе её нет
        $dpi = (int) round(((self::contentWidth($html) ?? $l->width) + 17) * 72 / $contentPt);
        $header = $header !== null && trim(strip_tags($header, '<img>')) !== '' ? self::inner(self::prepare($header)) : null;
        $footer = $footer !== null && trim(strip_tags($footer, '<img>')) !== '' ? self::inner(self::prepare($footer)) : null;
        // колонтитул в МИС — отдельный документ со своими отступами body (8 px слева и справа; сверено с письмом 24216)
        $hh = $header !== null && $l->headerEvery ? self::measure($header, $contentPt, $dpi) : 0.0;
        $fh = $footer !== null && $l->footerEvery ? self::measure($footer, $contentPt, $dpi) : 0.0;

        $css = '@page { margin: ' . self::n($mt + $hh) . 'pt ' . self::n($mr) . 'pt ' . self::n($mb + $fh) . 'pt ' . self::n($ml) . 'pt; }'
            . ' td, div, span { white-space: normal !important; overflow-wrap: anywhere; }'
            . ' table { table-layout: auto !important; } td.de { width: auto !important; } table.table-with-border > tbody > tr > td, table.table-with-border > tr > td { border: 1px solid rgb(105, 105, 105); }'
            . ' .misdoc-h p, .misdoc-f p, .misdoc-top p, .misdoc-end p { margin-top: 0; margin-bottom: 0; }'
            . ' .misdoc-h, .misdoc-f, .misdoc-top, .misdoc-end { padding: 0 8px; }'
            . ' .misdoc-h { position: fixed; left: 0; right: 0; top: -' . self::n($hh) . 'pt; height: ' . self::n($hh) . 'pt; overflow: hidden; }'
            . ' .misdoc-f { position: fixed; left: 0; right: 0; bottom: -' . self::n($fh) . 'pt; height: ' . self::n($fh) . 'pt; overflow: hidden; }';
        $body = self::prepare(self::linearize($html));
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
        // data: (картинки) на время правок прячутся: замены pt→px и др. портили base64 («…12pt…» внутри картинки) — картинка битая
        $data = [];
        $html = (string) preg_replace_callback('#data:[a-z]+/[a-z0-9.+-]+;base64,[A-Za-z0-9+/=\s]+#i', static function ($m) use (&$data) {
            $data[] = $m[0];

            return 'misdoc-data-' . (count($data) - 1) . '-x';
        }, $html);
        $html = self::widthsToCss(self::ptToPx(self::quoteFonts(self::clean($html))));

        return (string) preg_replace_callback('#misdoc-data-(\d+)-x#', static fn ($m) => $data[(int) $m[1]] ?? $m[0], $html);
    }

    /** Ширины ячеек своих строк таблицы (не вложенных) × $k: сумма ширин колонок не должна быть больше таблицы. */
    private static function scaleCells(\DOMElement $t, float $k): void
    {
        foreach ($t->childNodes as $c) {
            $rows = $c instanceof \DOMElement && in_array(strtolower($c->tagName), ['tbody', 'thead', 'tfoot'], true) ? iterator_to_array($c->childNodes) : [$c];
            foreach ($rows as $r) {
                if (!$r instanceof \DOMElement || strtolower($r->tagName) !== 'tr') {
                    continue;
                }
                foreach ($r->childNodes as $td) {
                    if ($td instanceof \DOMElement && ctype_digit(rtrim($td->getAttribute('width'), 'px'))) {
                        $td->setAttribute('width', (string) max(1, (int) floor((int) rtrim($td->getAttribute('width'), 'px') * $k)));
                    }
                }
            }
        }
    }

    /** Ширина вёрстки документа, px: самая широкая таблица (атрибут width или style width); null — не задана. */
    public static function contentWidth(string $html): ?int
    {
        $max = 0;
        if (preg_match_all('#<table\b[^>]*>#i', $html, $m)) {
            foreach ($m[0] as $tag) {
                if (preg_match('/\swidth\s*=\s*["\']?(\d+(?:\.\d+)?)(px)?["\'\s>]/i', $tag, $w) || preg_match('/[;"\'\s]width\s*:\s*(\d+(?:\.\d+)?)px/i', $tag, $w)) {
                    $max = max($max, (int) round((float) $w[1]));
                }
            }
        }

        return $max >= 300 && $max <= 3000 ? $max : null;
    }

    /**
     * МИС раскладывает документ таблицами (строка = раздел). dompdf не делит строку таблицы между страницами:
     * большой раздел целиком уезжает на следующую страницу и залезает на подвал. В таблицах без рамок, без rowspan, без page-break-inside:avoid
     * и не внутри другой таблицы строки в одну ячейку становятся блоками (высота → min-height, выравнивание — text-align),
     * строки в несколько колонок — маленькими таблицами со строкой-разметкой колонок.
     */
    public static function linearize(string $html): string
    {
        if (stripos($html, '<table') === false) {
            return $html;
        }
        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return $html;
        }
        $changed = false;
        // МИС пишет строкам `height:17px;line-height:1px`: у него высота строки — ровно height, текст её не раздвигает.
        // У dompdf 1px не действует (а span с «font: …» сбрасывает line-height на normal): line-height = height — у строки и её span
        foreach (iterator_to_array($dom->getElementsByTagName('*')) as $el) {
            $st = $el->getAttribute('style');
            if ($st === '' || !preg_match('/(?:^|;)\s*line-height\s*:\s*1px/i', $st) || !preg_match('/(?:^|;)\s*height\s*:\s*(\d+)px/i', $st, $hm)) {
                continue;
            }
            $lh = 'line-height:' . $hm[1] . 'px';
            $el->setAttribute('style', (string) preg_replace('/(?<=^|;)(\s*)line-height\s*:\s*1px/i', '$1' . $lh, $st));
            foreach (iterator_to_array($el->getElementsByTagName('span')) as $sp) {
                $sp->setAttribute('style', rtrim($sp->getAttribute('style'), '; ') . ($sp->getAttribute('style') !== '' ? ';' : '') . $lh . ';');
            }
            $changed = true;
        }
        // ячейка на несколько строк только с картинкой (подпись, печать): dompdf отдаёт её высоту первой строке (браузер — делит между
        // строками). Картинка — в блок нулевой высоты: строки сохраняют свою высоту, картинка рисуется поверх следующих, как в МИС.
        // Ячейки с текстом не трогаются (их высота нужна строкам)
        foreach (['td', 'th'] as $tag) {
            foreach (iterator_to_array($dom->getElementsByTagName($tag)) as $td) {
                if ((int) $td->getAttribute('rowspan') < 2 || $td->getElementsByTagName('img')->length === 0
                    || trim($td->textContent, " \t\n\r\0\x0B\u{A0}") !== '') {
                    continue;
                }
                $wrap = $dom->createElement('div');
                $wrap->setAttribute('style', 'height:0;overflow:visible;');
                while ($td->firstChild !== null) {
                    $wrap->appendChild($td->firstChild);
                }
                $td->appendChild($wrap);
                $td->removeAttribute('height');
                $td->setAttribute('style', (string) preg_replace('/(?:^|;)\s*height\s*:[^;]*/i', '', $td->getAttribute('style')));
                $changed = true;
            }
        }
        // пустая ячейка (только &nbsp;) — без строки текста: иначе полоса-разделитель высотой 2 px становится высотой в строку
        foreach (['td', 'th'] as $tag) {
            foreach (iterator_to_array($dom->getElementsByTagName($tag)) as $td) {
                if (trim($td->textContent, " \t\n\r\0\x0B\u{A0}") !== '') {
                    continue;
                }
                $inner = $td->getElementsByTagName('*');
                $only = true;
                foreach ($inner as $e) {
                    if (!in_array(strtolower($e->tagName), ['div', 'span', 'br', 'p'], true)) {
                        $only = false;
                        break;
                    }
                }
                if (!$only) {
                    continue;
                }
                while ($td->firstChild !== null) {
                    $td->removeChild($td->firstChild);
                }
                $td->setAttribute('style', rtrim($td->getAttribute('style'), '; ') . ';font-size:0;line-height:0;');
                $changed = true;
            }
        }
        $tables = iterator_to_array($dom->getElementsByTagName('table'));
        foreach ($tables as $t) {
            // у dompdf рамки border="1" действуют на все вложенные ячейки (селектор потомков), в браузере — только на свои
            if (!$t->hasAttribute('border')) {
                $t->setAttribute('border', '0');
                $changed = true;
            }
            // таблица шире своей ячейки (у МИС бывает: 700 px в ячейке 500 px) — в МИС обрезается, у dompdf раздвигает колонку
            // и уводит соседнюю (подпись) за край страницы: ширина ограничивается ячейкой
            $cw = 0; // ширина ближайшего предка с заданной шириной (ячейка — атрибут, таблица — атрибут или style)
            for ($a = $t->parentNode; $a instanceof \DOMElement && $cw === 0; $a = $a->parentNode) {
                if (in_array(strtolower($a->tagName), ['td', 'th', 'table'], true)) {
                    $aw = rtrim($a->getAttribute('width'), 'px');
                    if (ctype_digit($aw)) {
                        $cw = (int) $aw;
                    } elseif (strtolower($a->tagName) === 'table' && preg_match('/(?:^|;)\s*width\s*:\s*(\d+)px/i', $a->getAttribute('style'), $am)) {
                        $cw = (int) $am[1];
                    }
                    if ($cw > 0 && strtolower($a->tagName) === 'table') {
                        // внешняя таблица-рамка документа (718 px) — содержимое шире неё (801 px) в МИС выходит за неё, не ужимается
                        $top = true;
                        for ($u = $a->parentNode; $u instanceof \DOMElement; $u = $u->parentNode) {
                            if (strtolower($u->tagName) === 'table') {
                                $top = false;
                                break;
                            }
                        }
                        if ($top) {
                            $cw = -1;
                        }
                    }
                }
            }
            if ($cw > 0) {
                $st = $t->getAttribute('style');
                if (preg_match('/(^|;)\s*width\s*:\s*(\d+)px/i', $st, $wm) && (int) $wm[2] > $cw) {
                    $t->setAttribute('style', (string) preg_replace('/((?:^|;)\s*width\s*:\s*)\d+px/i', '${1}' . $cw . 'px', $st, 1));
                    self::scaleCells($t, $cw / (int) $wm[2]);
                    $changed = true;
                }
                if (ctype_digit(rtrim($t->getAttribute('width'), 'px')) && (int) $t->getAttribute('width') > $cw) {
                    $t->setAttribute('width', (string) $cw);
                    $changed = true;
                }
            }
        }
        foreach ($tables as $t) { // сверху вниз; таблица внутри оставшейся таблицы не трогается (рамки и колонки там важнее)
            /** @var \DOMElement $t */
            for ($a = $t->parentNode; $a !== null; $a = $a->parentNode) {
                if ($a instanceof \DOMElement && strtolower($a->tagName) === 'table') {
                    continue 2;
                }
            }
            $style = $t->getAttribute('style');
            if (preg_match('/page-break-inside\s*:\s*avoid/i', $style) || (int) $t->getAttribute('border') > 0 || preg_match('/\bborder(-style)?\s*:\s*[^;]*solid/i', $style) || str_contains(' ' . $t->getAttribute('class') . ' ', ' table-with-border ')) {
                continue;
            }
            $rows = [];
            foreach ($t->childNodes as $c) {
                if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['tbody', 'thead', 'tfoot'], true)) {
                    foreach ($c->childNodes as $r) {
                        if ($r instanceof \DOMElement && strtolower($r->tagName) === 'tr') {
                            $rows[] = $r;
                        }
                    }
                } elseif ($c instanceof \DOMElement && strtolower($c->tagName) === 'tr') {
                    $rows[] = $c;
                }
            }
            // строки: одна ячейка → блок; строки в несколько колонок (подписи, дата и «М.П.») — подряд идущие в маленькую таблицу
            // с той же строкой-разметкой колонок. rowspan — таблица остаётся целиком.
            $items = [];
            $colRow = null;
            $single = 0;
            foreach ($rows as $r) {
                $tds = [];
                foreach ($r->childNodes as $c) {
                    if ($c instanceof \DOMElement && in_array(strtolower($c->tagName), ['td', 'th'], true)) {
                        $tds[] = $c;
                    }
                }
                foreach ($tds as $td) {
                    if ((int) $td->getAttribute('rowspan') > 1) {
                        continue 3;
                    }
                }
                $filled = array_values(array_filter($tds, static fn ($td) => trim($td->textContent, " \t\n\r\0\x0B\u{A0}") !== '' || $td->getElementsByTagName('*')->length > 0));
                if (count($tds) > 1 && $filled === []) {
                    $colRow ??= $r; // строка-разметка колонок
                    continue;
                }
                if (count($tds) === 1) {
                    $items[] = [$r, $tds[0]];
                    $single++;
                } elseif ($tds !== []) {
                    $items[] = [$r, null];
                }
            }
            if ($single < 2) {
                continue;
            }
            $div = $dom->createElement('div');
            $w = $t->getAttribute('width');
            $css = preg_replace('/\b(border-collapse|table-layout|border-spacing)\s*:[^;]*;?/i', '', $style);
            if ($w !== '' && !preg_match('/(^|;)\s*width\s*:/i', $css)) {
                $css = 'width:' . (ctype_digit($w) ? $w . 'px' : $w) . ';' . $css;
            }
            $div->setAttribute('style', trim((string) $css));
            if ($t->getAttribute('class') !== '') {
                $div->setAttribute('class', $t->getAttribute('class'));
            }
            $mini = null;
            foreach ($items as [$r, $td]) {
                if ($td === null) {
                    if ($mini === null) {
                        $mini = $t->cloneNode(false);
                        if ($colRow !== null) {
                            $mini->appendChild($colRow->cloneNode(true));
                        }
                        $div->appendChild($mini);
                    }
                    $mini->appendChild($r);
                    continue;
                }
                $mini = null;
                $d = $dom->createElement('div');
                $cs = $td->getAttribute('style');
                $h = $td->getAttribute('height') ?: $r->getAttribute('height');
                $cs = (string) preg_replace_callback('/(^|;)\s*height\s*:/i', static fn ($m) => $m[1] . 'min-height:', $cs);
                if ($h !== '' && !preg_match('/min-height\s*:/i', $cs)) {
                    $cs = 'min-height:' . (ctype_digit($h) ? $h . 'px' : $h) . ';' . $cs;
                }
                if ($td->getAttribute('align') !== '') {
                    $cs = 'text-align:' . $td->getAttribute('align') . ';' . $cs;
                }
                $cs = (string) preg_replace('/(^|;)\s*vertical-align\s*:[^;]*;?/i', '$1', $cs);
                $d->setAttribute('style', trim($cs));
                if ($td->getAttribute('class') !== '') {
                    $d->setAttribute('class', $td->getAttribute('class'));
                }
                while ($td->firstChild !== null) {
                    $d->appendChild($td->firstChild);
                }
                $div->appendChild($d);
            }
            $t->parentNode->replaceChild($div, $t);
            $changed = true;
        }
        if (!$changed) {
            return $html;
        }
        $out = (string) $dom->saveHTML($dom->documentElement);

        return (preg_match('/^\s*<!doctype[^>]*>/i', $html, $dt) ? $dt[0] . "\n" : '') . $out;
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

    public static function inner(string $h): string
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
        $d->loadHtml('<html><head><style>@page { margin: 0; } body { margin: 0; padding: 0 8px; } td, div, span { white-space: normal !important; } table { table-layout: auto !important; } td.de { width: auto !important; } p { margin-top: 0; margin-bottom: 0; }</style></head><body>' . $html . '</body></html>', 'UTF-8');
        $max = 0.0;
        // после render() дерево кадров уже освобождено — нижняя граница собирается по ходу отрисовки
        $d->setCallbacks(['misdoc-measure' => ['event' => 'end_frame', 'f' => static function ($frame) use (&$max) {
            // только верхние блоки колонтитула (дети body): у вложенных строк и картинок низ бывает ниже своего блока
            $node = $frame->get_node();
            // пробелы между тегами (#text) — в МИС схлопываются, у dompdf дают лишнюю строку
            if (in_array($node->nodeName, ['html', 'body', '#document'], true) || ($node->nodeName === '#text' && trim((string) $node->nodeValue) === '') || $node->parentNode === null || $node->parentNode->nodeName !== 'body') {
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
        // высота строки текста: dompdf берёт рамку шрифта (у Times New Roman ~1,5 кегля), браузер МИС — ~1,15 (сверено с письмом 24216)
        $opts->set('fontHeightRatio', self::FONT_HEIGHT_RATIO);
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
    public static function paperPt(DocLayout $l): array
    {
        $mm = ['A4' => [210, 297], 'A5' => [148, 210], 'A3' => [297, 420], 'LETTER' => [215.9, 279.4]][$l->paper] ?? [210, 297];
        $w = $mm[0] * 72 / 25.4;
        $h = $mm[1] * 72 / 25.4;

        return $l->orientation === 'landscape' ? [$h, $w] : [$w, $h];
    }

    public static function n(float $v): string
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
