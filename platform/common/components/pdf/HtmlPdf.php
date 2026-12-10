<?php
// namespace common\components\pdf

declare(strict_types=1);

namespace common\components\pdf;

use Symfony\Component\Process\Process;
use Yii;

/**
 * HTML → PDF и PDF → JPG для модулей: браузерным движком (Chromium без окна) или dompdf (PHP, упрощённая вёрстка: без flex и grid).
 * HTML — полный документ со своими стилями и `@page`; внешние адреса не загружаются (только встроенные data: картинки).
 * Путь к Chromium — настройка `pdf.chrome_path` (модуль «Система»), пусто — ищется сам.
 */
final class HtmlPdf
{
    public const ENGINES = ['dompdf', 'chrome'];

    private const BROWSERS = ['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'];

    /** Путь к Chromium: из настройки или первый найденный в PATH; null — не установлен (или путь в настройке неверный). */
    public static function chromeBinary(): ?string
    {
        $set = trim((string) (Yii::$app !== null && Yii::$app->has('settings') ? (Yii::$app->settings->get('pdf.chrome_path') ?? '') : ''));
        if ($set !== '') {
            return is_file($set) && is_executable($set) ? $set : null;
        }
        foreach (self::BROWSERS as $b) {
            if (($path = self::which($b)) !== null) {
                return $path;
            }
        }

        return null;
    }

    /** PDF браузерным движком. @throws PdfException нет Chromium или он не создал PDF */
    public static function chrome(string $html, int $timeout = 120): string
    {
        $bin = self::chromeBinary();
        if ($bin === null) {
            throw new PdfException('Chromium не найден (apt install chromium или путь в настройке «Путь к Chromium»).');
        }
        $dir = rtrim(sys_get_temp_dir(), '/') . '/pdf-chrome-' . bin2hex(random_bytes(6));
        if (!@mkdir($dir, 0700) && !is_dir($dir)) {
            throw new PdfException('Не удалось создать временную папку для Chromium.');
        }
        try {
            file_put_contents($dir . '/doc.html', $html);
            $p = new Process([
                $bin, '--headless', '--no-sandbox', '--disable-gpu', '--disable-dev-shm-usage', '--no-first-run', '--no-default-browser-check',
                '--disable-extensions', '--disable-sync', '--disable-background-networking', '--disable-component-update', '--mute-audio',
                '--host-resolver-rules=MAP * ~NOTFOUND', '--allow-file-access-from-files', '--user-data-dir=' . $dir . '/profile',
                '--no-pdf-header-footer', '--print-to-pdf=' . $dir . '/doc.pdf', 'file://' . $dir . '/doc.html',
            ], $dir, ['HOME' => $dir], null, $timeout);
            $p->run();
            $pdf = is_file($dir . '/doc.pdf') ? (string) file_get_contents($dir . '/doc.pdf') : '';
            if (!str_starts_with($pdf, '%PDF')) {
                throw new PdfException('Chromium не создал PDF: ' . mb_substr(trim($p->getErrorOutput() . ' ' . $p->getOutput()), -500));
            }

            return $pdf;
        } finally {
            (new Process(['rm', '-rf', $dir]))->run();
        }
    }

    /** PDF через dompdf (шрифт по умолчанию DejaVu Sans, A4). @throws PdfException нет библиотеки */
    public static function dompdf(string $html): string
    {
        if (!class_exists(\Dompdf\Dompdf::class)) {
            throw new PdfException('На сервере нет библиотеки dompdf (обновите набор установки — composer).');
        }
        $opts = new \Dompdf\Options();
        $opts->set('defaultFont', 'DejaVu Sans');
        $opts->set('isRemoteEnabled', false); // только встроенные картинки (data:)
        $opts->set('isHtml5ParserEnabled', true);
        $opts->set('chroot', [sys_get_temp_dir()]);
        $tmp = sys_get_temp_dir() . '/dompdf-' . getmypid();
        @mkdir($tmp, 0700, true);
        $opts->set('tempDir', $tmp);
        $opts->set('fontCache', $tmp);
        $d = new \Dompdf\Dompdf($opts);
        $d->setPaper('A4', 'portrait');
        $d->loadHtml($html, 'UTF-8');
        $d->render();

        return (string) $d->output();
    }

    /** Все страницы PDF → JPEG 150 dpi одной картинкой (страницы друг под другом, пустой низ последней срезан). @throws PdfException нет poppler-utils */
    public static function jpg(string $pdf): string
    {
        $bin = self::which('pdftoppm');
        if ($bin === null) {
            throw new PdfException('На сервере нет poppler-utils (apt install poppler-utils).');
        }
        $dir = sys_get_temp_dir() . '/pdf-jpg-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            file_put_contents($dir . '/b.pdf', $pdf);
            $p = new Process([$bin, '-jpeg', '-jpegopt', 'quality=88', '-r', '150', $dir . '/b.pdf', $dir . '/p'], null, null, null, 60);
            $p->run();
            $pages = glob($dir . '/p*.jpg') ?: [];
            sort($pages, SORT_NATURAL);
            if (!$p->isSuccessful() || $pages === []) {
                throw new PdfException(mb_strimwidth(trim($p->getErrorOutput()), 0, 200, '…'));
            }
            if (!function_exists('imagecreatefromjpeg')) {
                return (string) file_get_contents($pages[0]);
            }
            $imgs = array_map('imagecreatefromjpeg', $pages);
            $last = count($imgs) - 1;
            $hs = array_map('imagesy', $imgs);
            $hs[$last] = self::usedHeight($imgs[$last]);
            $w = max(array_map('imagesx', $imgs));
            $out = imagecreatetruecolor($w, array_sum($hs));
            imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
            $y = 0;
            foreach ($imgs as $i => $im) {
                imagecopy($out, $im, 0, $y, 0, 0, imagesx($im), $hs[$i]);
                $y += $hs[$i];
            }
            ob_start();
            imagejpeg($out, null, 88);

            return (string) ob_get_clean();
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            @rmdir($dir);
        }
    }

    /** Высота страницы до последней непустой строки + поле. */
    private static function usedHeight(\GdImage $im): int
    {
        $w = imagesx($im);
        $h = imagesy($im);
        for ($y = $h - 1; $y > 0; $y--) {
            for ($x = 0; $x < $w; $x += 3) {
                $c = imagecolorat($im, $x, $y);
                if ((($c >> 16) & 255) < 235 || (($c >> 8) & 255) < 235 || ($c & 255) < 235) {
                    return min($h, $y + 90);
                }
            }
        }

        return $h;
    }

    private static function which(string $bin): ?string
    {
        foreach (array_unique(array_merge(explode(PATH_SEPARATOR, (string) getenv('PATH') ?: ''), ['/usr/local/bin', '/usr/bin', '/bin'])) as $dir) {
            if ($dir !== '' && is_file($dir . '/' . $bin) && is_executable($dir . '/' . $bin)) {
                return $dir . '/' . $bin;
            }
        }

        return null;
    }
}
