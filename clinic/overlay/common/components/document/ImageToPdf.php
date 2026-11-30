<?php

declare(strict_types=1);

namespace common\components\document;

use Yii;

/**
 * Одно изображение (JPEG или PNG) → одностраничный PDF формата A4 (книжная или альбомная ориентация по пропорциям снимка, поля 15 мм, картинка вписана).
 * Без внешних программ: GD + zlib. JPEG без поворота по EXIF и без CMYK встраивается как есть (без повторного сжатия); остальное приводится к RGB.
 * PNG встраивается без потерь (прозрачность заливается белым).
 */
final class ImageToPdf
{
    private const MARGIN = 42.5; // 15 мм в пунктах

    /** @throws DocumentException файл не читается как изображение */
    public static function convert(string $srcPath): string
    {
        return self::convertMany([$srcPath]);
    }

    /**
     * Несколько изображений → один PDF, по странице на изображение, в порядке списка.
     *
     * @param string[] $paths
     * @throws DocumentException
     */
    public static function convertMany(array $paths): string
    {
        if ($paths === []) {
            throw new DocumentException(Yii::t('medadmin', 'Нет изображений для преобразования в PDF.'));
        }
        $objs = [];
        $kids = [];
        $next = 3; // 1 — каталог, 2 — список страниц; дальше по три объекта на страницу: страница, содержимое, изображение
        foreach (array_values($paths) as $srcPath) {
            [$w, $h, $data, $filter] = self::image($srcPath);
            // страница A4: ориентация по пропорциям снимка, картинка вписывается в поля
            [$pw, $ph] = $w > $h ? [841.89, 595.28] : [595.28, 841.89];
            $scale = min(($pw - 2 * self::MARGIN) / $w, ($ph - 2 * self::MARGIN) / $h);
            [$iw, $ih] = [$w * $scale, $h * $scale];
            $content = sprintf('q %.2F 0 0 %.2F %.2F %.2F cm /Im0 Do Q', $iw, $ih, ($pw - $iw) / 2, ($ph - $ih) / 2);
            [$pg, $ct, $im] = [$next, $next + 1, $next + 2];
            $next += 3;
            $kids[] = $pg . ' 0 R';
            $objs[$pg] = sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Resources << /XObject << /Im0 %d 0 R >> >> /Contents %d 0 R >>', $pw, $ph, $im, $ct);
            $objs[$ct] = '<< /Length ' . strlen($content) . " >>\nstream\n" . $content . "\nendstream";
            $objs[$im] = sprintf("<< /Type /XObject /Subtype /Image /Width %d /Height %d /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter %s /Length %d >>\nstream\n", $w, $h, $filter, strlen($data)) . $data . "\nendstream";
        }
        $objs[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objs[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . count($kids) . ' >>';
        ksort($objs);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objs as $n => $body) {
            $offsets[$n] = strlen($pdf);
            $pdf .= $n . " 0 obj\n" . $body . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $pdf .= sprintf("%010d 00000 n \n", $off);
        }

        return $pdf . 'trailer << /Size ' . (count($objs) + 1) . ' /Root 1 0 R >>' . "\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    /** @return array{0:int,1:int,2:string,3:string} ширина, высота, данные, фильтр PDF */
    private static function image(string $srcPath): array
    {
        $info = @getimagesize($srcPath);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            throw new DocumentException(Yii::t('medadmin', 'Не удалось прочитать изображение для преобразования в PDF.'));
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        if ($w < 1 || $h < 1 || $w * $h > 100000000) {
            throw new DocumentException(Yii::t('medadmin', 'Изображение слишком большое для преобразования в PDF.'));
        }
        if ($info[2] === IMAGETYPE_JPEG && ($info['channels'] ?? 3) === 3 && self::exifOrientation($srcPath) === 1) {
            return [$w, $h, (string) file_get_contents($srcPath), '/DCTDecode'];
        }
        $im = self::load($srcPath, $info[2]);
        if ($info[2] === IMAGETYPE_JPEG) {
            $im = self::rotate($im, self::exifOrientation($srcPath));
        }
        [$w, $h] = [imagesx($im), imagesy($im)];
        if ($info[2] === IMAGETYPE_JPEG) {
            ob_start();
            imagejpeg($im, null, 92);
            $data = (string) ob_get_clean();
            $filter = '/DCTDecode';
        } else {
            $data = (string) gzcompress(self::rawRgb($im, $w, $h), 6);
            $filter = '/FlateDecode';
        }
        imagedestroy($im);

        return [$w, $h, $data, $filter];
    }

    private static function load(string $path, int $type): \GdImage
    {
        $im = $type === IMAGETYPE_JPEG ? @imagecreatefromjpeg($path) : @imagecreatefrompng($path);
        if ($im === false) {
            throw new DocumentException(Yii::t('medadmin', 'Не удалось прочитать изображение для преобразования в PDF.'));
        }

        return $im;
    }

    /** Ориентация из EXIF (фото с телефона часто «лежит на боку»); 1 — без поворота. */
    private static function exifOrientation(string $path): int
    {
        if (!function_exists('exif_read_data')) {
            return 1;
        }
        $exif = @exif_read_data($path);

        return is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
    }

    private static function rotate(\GdImage $im, int $o): \GdImage
    {
        $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if (in_array($o, [2, 4, 5, 7], true)) {
            imageflip($im, $o === 2 || $o === 5 || $o === 7 ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL);
            $angle = [5 => 90, 7 => -90][$o] ?? 0;
        }
        if ($angle !== 0) {
            $r = imagerotate($im, $angle, 0xFFFFFF);
            if ($r !== false) {
                imagedestroy($im);

                return $r;
            }
        }

        return $im;
    }

    /** RGB-байты построчно; полупрозрачные пиксели смешиваются с белым. */
    private static function rawRgb(\GdImage $im, int $w, int $h): string
    {
        $out = '';
        $true = imageistruecolor($im);
        for ($y = 0; $y < $h; $y++) {
            $row = '';
            for ($x = 0; $x < $w; $x++) {
                $c = imagecolorat($im, $x, $y);
                if (!$true) {
                    $c = imagecolorsforindex($im, $c);
                    $a = (int) $c['alpha'];
                    [$r, $g, $b] = [$c['red'], $c['green'], $c['blue']];
                } else {
                    $a = ($c >> 24) & 0x7F;
                    [$r, $g, $b] = [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
                }
                if ($a > 0) {
                    $k = $a / 127; // 0 — непрозрачный, 127 — прозрачный
                    $r = (int) round($r * (1 - $k) + 255 * $k);
                    $g = (int) round($g * (1 - $k) + 255 * $k);
                    $b = (int) round($b * (1 - $k) + 255 * $k);
                }
                $row .= chr($r) . chr($g) . chr($b);
            }
            $out .= $row;
        }

        return $out;
    }
}
