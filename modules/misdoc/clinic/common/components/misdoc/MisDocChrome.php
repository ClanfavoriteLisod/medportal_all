<?php

declare(strict_types=1);

namespace common\components\misdoc;

use Symfony\Component\Process\Process;
use Yii;

/**
 * HTML документа МИС → PDF через Chromium без окна (настройка `misdoc.pdf_engine` = chrome). Вёрстку разбирает браузер — как в МИС
 * (EVO HTML to PDF), без подгонок dompdf. Страница, поля, колонтитулы, номера страниц и масштаб — те же правила, что в MisDocPdf.
 */
final class MisDocChrome
{
    private const BINARIES = ['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'];

    /** Путь к браузеру: из настройки или первый найденный; null — не установлен. */
    public static function binary(): ?string
    {
        $set = trim((string) (Yii::$app !== null && Yii::$app->has('settings') ? (Yii::$app->settings->get('misdoc.chrome_path') ?? '') : ''));
        if ($set !== '') {
            return is_file($set) && is_executable($set) ? $set : null;
        }
        foreach (self::BINARIES as $b) {
            foreach (explode(PATH_SEPARATOR, (string) getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin') as $dir) {
                if ($dir !== '' && is_file($dir . '/' . $b) && is_executable($dir . '/' . $b)) {
                    return $dir . '/' . $b;
                }
            }
        }

        return null;
    }

    public static function render(string $html, DocLayout $l, ?string $header = null, ?string $footer = null, ?string $bin = null): string
    {
        $bin ??= self::binary();
        if ($bin === null) {
            throw new \RuntimeException('Chromium не найден (google-chrome / chromium) — установите его или укажите путь в настройке модуля.');
        }
        [$pw, $ph] = MisDocPdf::paperPt($l);
        [$ml, $mt, $mr, $mb] = array_map(static fn ($v) => MisDocPdf::mm((int) $v) * 72 / 25.4, $l->margins);
        $mt = max(0.0, $mt - 3.3 * 72 / 25.4);
        $mb = max(0.0, $mb - 3.3 * 72 / 25.4);
        $contentPt = $pw - $ml - $mr;
        // ширина вёрстки + отступы body (8 px с каждой стороны) — во всю ширину страницы между полями (как в MisDocPdf)
        // масштаб — как у dompdf (целое dpi; сверено с письмами МИС): px → pt = 72 / dpi, у браузера 1 px = 0,75 pt
        // ширина вёрстки во всю полосу страницы; у МИС (EVO) полоса — ширина документа + 13 px (сверено с письмом 24216: 718 px → 538 pt,
        // правый отступ body 8 px выходит за полосу). Шире — браузер сам ужимает страницу (масштаб «по ширине»)
        $wpx = (MisDocPdf::contentWidth($html) ?? $l->width) + 13;
        $zoom = $contentPt / ($wpx * 0.75);
        $n = [MisDocPdf::class, 'n'];

        $header = $header !== null && trim(strip_tags($header, '<img>')) !== '' ? MisDocPdf::inner(MisDocPdf::clean($header)) : null;
        $footer = $footer !== null && trim(strip_tags($footer, '<img>')) !== '' ? MisDocPdf::inner(MisDocPdf::clean($footer)) : null;

        $box = static fn (string $t, float $size) => '"' . addcslashes($t, "\"\\\n") . '"; font: ' . $size . 'pt "Times New Roman"; color: #000;';
        $css = self::fontFaces()
            . '@page { size: ' . $n($pw) . 'pt ' . $n($ph) . 'pt; margin: ' . $n($mt) . 'pt ' . $n($mr) . 'pt ' . $n($mb) . 'pt ' . $n($ml) . 'pt;'
            . ($l->leftHeader !== '' ? ' @top-left { content: ' . $box($l->leftHeader, 9.5) . ' vertical-align: top; padding-top: 4pt; }' : '')
            . ($l->leftFooter !== '' ? ' @bottom-left { content: ' . $box($l->leftFooter, 9.5) . ' vertical-align: bottom; padding-bottom: 4pt; }' : '')
            . ($l->pageNumbers ? ' @bottom-right { content: "Сторінка " counter(page) " з " counter(pages); font: 10pt "Times New Roman"; color: #000; vertical-align: bottom; padding-bottom: 4pt; }' : '')
            . ' }'
            . (!$l->firstPage ? ' @page :first { @top-left { content: none; } @bottom-left { content: none; } @bottom-right { content: none; } }' : '')
            . ' html { zoom: ' . round($zoom, 6) . '; -webkit-print-color-adjust: exact; print-color-adjust: exact; }'
            // место под колонтитулы — на каждой странице (clone), высоту ставит скрипт ниже по готовой вёрстке
            . ' body { -webkit-box-decoration-break: clone; box-decoration-break: clone; }'
            // колонтитул в МИС — отдельный документ со своими отступами body (8 px); абзацы без полей (сверено с письмом 24216)
            . ' .misdoc-h, .misdoc-f { position: fixed; left: 0; width: ' . ($wpx - 16) . 'px; padding: 0 8px; overflow: hidden; }'
            . ' .misdoc-f img { vertical-align: bottom; }'
            . ' .misdoc-h p, .misdoc-f p, .misdoc-top p, .misdoc-end p { margin-top: 0; margin-bottom: 0; }'
            . ' .misdoc-h { top: 0; } .misdoc-f { bottom: 0; }';
        $fixed = ($header !== null && $l->headerEvery ? '<div class="misdoc-h">' . $header . '</div>' : '')
            . ($footer !== null && $l->footerEvery ? '<div class="misdoc-f">' . $footer . '</div>' : '');
        $top = $header !== null && !$l->headerEvery ? '<div class="misdoc-top">' . $header . '</div>' : '';
        $end = ($footer !== null && !$l->footerEvery ? '<div class="misdoc-end">' . $footer . '</div>' : '')
            . '<script>(function(){var b=document.body,h=document.querySelector(".misdoc-h"),f=document.querySelector(".misdoc-f");'
            . 'if(h){b.style.paddingTop=h.offsetHeight+"px";}if(f){b.style.paddingBottom=f.offsetHeight+"px";}})();</script>';

        $body = MisDocPdf::clean($html);
        $body = stripos($body, '</head>') !== false ? str_ireplace('</head>', '<style>' . $css . '</style></head>', $body) : '<style>' . $css . '</style>' . $body;
        if (preg_match('#<body[^>]*>#i', $body, $bm, PREG_OFFSET_CAPTURE)) {
            $at = $bm[0][1] + strlen($bm[0][0]);
            $body = substr($body, 0, $at) . $fixed . $top . substr($body, $at);
            $body = stripos($body, '</body>') !== false ? str_ireplace('</body>', $end . '</body>', $body) : $body . $end;
        } else {
            $body = $fixed . $top . $body . $end;
        }
        if (!preg_match('#<meta[^>]+charset#i', $body)) {
            $body = '<meta charset="UTF-8">' . $body;
        }

        $dir = rtrim(sys_get_temp_dir(), '/') . '/misdoc-chrome-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new \RuntimeException('Не удалось создать временную папку для Chromium.');
        }
        try {
            file_put_contents($dir . '/doc.html', $body);
            $p = new Process([
                $bin, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--no-first-run', '--no-default-browser-check',
                '--disable-extensions', '--disable-sync', '--disable-background-networking', '--disable-component-update', '--mute-audio',
                '--host-resolver-rules=MAP * ~NOTFOUND', '--allow-file-access-from-files', '--user-data-dir=' . $dir . '/profile',
                '--no-pdf-header-footer', '--print-to-pdf=' . $dir . '/doc.pdf', 'file://' . $dir . '/doc.html',
            ], $dir, ['HOME' => $dir], null, 120);
            $p->run();
            $pdf = is_file($dir . '/doc.pdf') ? (string) file_get_contents($dir . '/doc.pdf') : '';
            if (!str_starts_with($pdf, '%PDF')) {
                throw new \RuntimeException('Chromium не создал PDF: ' . mb_substr(trim($p->getErrorOutput() . ' ' . $p->getOutput()), -500));
            }

            return $pdf;
        } finally {
            (new Process(['rm', '-rf', $dir]))->run();
        }
    }

    /** Шрифты МИС из common/fonts (браузер возьмёт только те, что встречаются в документе). */
    private static function fontFaces(): string
    {
        $css = '';
        foreach (MisDocPdf::FONTS as $family => $files) {
            foreach ([[400, 'normal'], [700, 'normal'], [400, 'italic'], [700, 'italic']] as $i => [$w, $s]) {
                $file = MisDocPdf::fontsDir() . '/' . $files[$i] . '.ttf';
                if (is_file($file)) {
                    $css .= '@font-face { font-family: "' . $family . '"; src: url("file://' . $file . '") format("truetype"); font-weight: ' . $w . '; font-style: ' . $s . '; }';
                }
            }
        }

        return $css;
    }
}
