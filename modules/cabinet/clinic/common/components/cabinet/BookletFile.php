<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\PortalLang;
use common\components\qr\QrCode;
use common\components\portal\Branding;
use Symfony\Component\Process\Process;
use yii\helpers\Html;

/**
 * Буклет файлом для письма: PDF (dompdf, шрифт DejaVu — кириллица) или JPG (страницы PDF → poppler `pdftoppm`, склеены в одну картинку).
 * Строится из той же модели листа (BookletSheet), что печатная страница и письмо: логотип, контакты, приветствие, блоки с QR-кодом и ссылкой.
 */
final class BookletFile
{
    public const FORMATS = ['pdf', 'jpg'];

    /**
     * @param array<string,mixed> $m модель листа (BookletSheet)
     * @return array{data: string, name: string, mime: string}
     */
    public static function render(array $m, string $lang, string $format, string $baseName): array
    {
        $pdf = self::pdf($m, $lang);
        if ($format === 'pdf') {
            return ['data' => $pdf, 'name' => $baseName . '.pdf', 'mime' => 'application/pdf'];
        }

        return ['data' => self::jpg($pdf), 'name' => $baseName . '.jpg', 'mime' => 'image/jpeg'];
    }

    public static function pdf(array $m, string $lang): string
    {
        if (!class_exists(\Dompdf\Dompdf::class)) {
            throw new CabinetActionException(\Yii::t('medadmin', 'PDF не собрать: на сервере нет библиотеки dompdf (обновите набор установки — composer).'));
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
        $d->loadHtml(self::html($m, $lang), 'UTF-8');
        $d->render();

        return (string) $d->output();
    }

    /** Все страницы PDF → JPEG 150 dpi, одна картинка (страницы друг под другом). */
    public static function jpg(string $pdf): string
    {
        $bin = self::which('pdftoppm');
        if ($bin === null) {
            throw new CabinetActionException(\Yii::t('medadmin', 'JPG не собрать: на сервере нет poppler-utils (apt install poppler-utils).'));
        }
        $dir = sys_get_temp_dir() . '/booklet-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        try {
            file_put_contents($dir . '/b.pdf', $pdf);
            $p = new Process([$bin, '-jpeg', '-jpegopt', 'quality=88', '-r', '150', $dir . '/b.pdf', $dir . '/p'], null, null, null, 60);
            $p->run();
            $pages = glob($dir . '/p*.jpg') ?: [];
            sort($pages, SORT_NATURAL);
            if (!$p->isSuccessful() || $pages === []) {
                throw new CabinetActionException(\Yii::t('medadmin', 'JPG не собрать: {error}', ['error' => mb_strimwidth(trim($p->getErrorOutput()), 0, 200, '…')]));
            }
            if (!function_exists('imagecreatefromjpeg')) {
                return (string) file_get_contents($pages[0]);
            }
            $imgs = array_map('imagecreatefromjpeg', $pages);
            $last = count($imgs) - 1;
            $hs = array_map('imagesy', $imgs);
            $hs[$last] = self::usedHeight($imgs[$last]); // пустой низ последней страницы не нужен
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

    /** Высота страницы до последней непустой строки + поле 60 px (как отступ сверху). */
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

    /** Разметка листа для dompdf: таблицы и простые стили (dompdf не знает flex/grid). */
    public static function html(array $m, string $lang): string
    {
        $h = static fn (?string $s): string => Html::encode((string) $s);
        $logo = Branding::logo();
        $logoSrc = $logo !== null && in_array($logo['mime'], ['image/png', 'image/jpeg', 'image/gif'], true)
            ? 'data:' . $logo['mime'] . ';base64,' . base64_encode((string) file_get_contents($logo['path'])) : null;
        $printed = PortalLang::t('Распечатано {date}', ['date' => date('d.m.Y')], $lang);
        ob_start();
        ?><!doctype html><html><head><meta charset="utf-8"><style>
@page { margin: 16mm 14mm; }
body { font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; color: #1d2a2a; }
.head { width: 100%; border-bottom: 2px solid #12936f; padding-bottom: 8px; margin-bottom: 14px; }
.head td { vertical-align: middle; }
.contacts { text-align: right; font-size: 9pt; color: #4b5a5a; }
.contacts strong { color: #12936f; font-size: 10.5pt; }
h1 { font-size: 15pt; margin: 0 0 8px; }
.hello { margin: 0 0 6px; font-size: 11.5pt; }
.lead { margin: 0 0 14px; color: #4b5a5a; }
.box { border: 1px solid #c9ddd7; border-radius: 6px; padding: 10px 12px; margin: 0 auto 12px; text-align: center; }
.box h2 { color: #12936f; font-size: 12pt; margin: 0 0 6px; }
.note { font-size: 9pt; color: #4b5a5a; margin: 2px 0; }
.url { font-family: "DejaVu Sans Mono", monospace; font-size: 8pt; word-wrap: break-word; margin: 6px 0; }
dl { text-align: left; margin: 6px 0 0; }
dt { font-size: 9pt; color: #4b5a5a; margin-top: 4px; }
dd { margin: 0 0 2px; font-weight: bold; }
dd.pw { font-family: "DejaVu Sans Mono", monospace; font-size: 13pt; letter-spacing: 1px; }
.warn { border: 1px solid #f0d78a; background: #fff8e1; border-radius: 6px; padding: 8px 10px; font-size: 9pt; margin-top: 6px; }
.foot { text-align: right; font-size: 8pt; color: #7d8a8a; margin-top: 8px; }
</style></head><body>
<table class="head"><tr>
    <td><?php if ($logoSrc !== null): ?><img src="<?= $h($logoSrc) ?>" style="max-height:62px;max-width:220px" alt=""><?php endif; ?></td>
    <td class="contacts"><?php foreach ($m['contacts'] as [$label, $value]): ?><div><?= $h($label) ?><br><strong><?= $h($value) ?></strong></div><?php endforeach; ?></td>
</tr></table>
<?php if (($m['title'] ?? null) !== null): ?><h1><?= $h($m['title']) ?></h1><?php endif; ?>
<p class="hello"><?= str_replace($h($m['name']), '<strong>' . $h($m['name']) . '</strong>', $h($m['hello'])) ?></p>
<p class="lead"><?= $h($m['lead']) ?></p>
<?php foreach ($m['boxes'] as $b): ?>
<div class="box" style="width:<?= $m['single'] ? '70%' : '92%' ?>">
    <h2><?= $b['n'] !== null ? $h((string) $b['n']) . '. ' : '' ?><?= $h($b['title']) ?></h2>
    <?php foreach ($b['notes'] as $note): ?><div class="note"><?= $h($note) ?></div><?php endforeach; ?>
    <?php if ($b['qr'] !== null && ($png = QrCode::png($b['qr'], 5, 2)) !== null): ?><div style="margin:8px 0"><img src="data:image/png;base64,<?= base64_encode($png) ?>" style="width:120px;height:120px" alt=""></div><?php endif; ?>
    <?php if ($b['url'] !== null): ?><div class="url"><?= $h($b['url']) ?></div><?php endif; ?>
    <?php if ($b['rows'] !== []): ?><dl><?php foreach ($b['rows'] as [$label, $value, $mono]): ?><dt><?= $h($label) ?></dt><dd<?= $mono ? ' class="pw"' : '' ?>><?= $h($value) ?></dd><?php endforeach; ?></dl><?php endif; ?>
    <?php if ($b['after'] !== null): ?><div class="note" style="margin-top:6px"><?= $h($b['after']) ?></div><?php endif; ?>
</div>
<?php endforeach; ?>
<div class="warn"><?= $h($m['warn']) ?></div>
<div class="foot"><?= $h($printed) ?></div>
</body></html>
<?php

        return (string) ob_get_clean();
    }

    private static function which(string $bin): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin') as $dir) {
            if ($dir !== '' && is_executable($dir . '/' . $bin)) {
                return $dir . '/' . $bin;
            }
        }
        foreach (['/usr/bin/', '/usr/local/bin/'] as $dir) {
            if (is_executable($dir . $bin)) {
                return $dir . $bin;
            }
        }

        return null;
    }
}
