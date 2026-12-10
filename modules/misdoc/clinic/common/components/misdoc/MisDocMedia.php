<?php
// namespace common\components\misdoc

declare(strict_types=1);

namespace common\components\misdoc;

use common\models\NetShare;
use Symfony\Component\Process\Process;
use Yii;

/**
 * Вложения документов МИС (сканы, PDF): в HTML документа — `src="Attachments\20231228_<guid>_Page0мрт.png"`,
 * сами файлы — на сервере МИС, папка MediaCache: `<ГГГГММ>\<ГГГГММДД>\Attachments\<имя>`. Папка подключается
 * модулем «Сетевые диски» (только чтение), диск выбирается настройкой `misdoc.media_share`.
 * Картинки страниц (`…_Page<N><имя>.png`) МИС делает из PDF-вложения: если картинки нет — страница N берётся из
 * `…_<имя>.pdf` той же папки (poppler `pdftoppm`).
 */
final class MisDocMedia
{
    /** Папка MediaCache на сервере; null — диск не выбран или недоступен. */
    public static function root(): ?string
    {
        $id = (string) (Yii::$app->settings->get('misdoc.media_share') ?? '');
        if ($id === '' || !class_exists(NetShare::class)) {
            return null;
        }
        $share = NetShare::findOne((int) $id);
        $dir = $share?->mountPoint();

        return $dir !== null && is_dir($dir) ? $dir : null;
    }

    /** Ссылки `Attachments\…` в HTML → data:. Не найдено — предупреждение, ссылка остаётся. */
    public static function images(string $html, array &$warnings): string
    {
        if (!preg_match('#\bsrc\s*=\s*"Attachments[\\\\/]#i', $html)) {
            return $html;
        }
        $root = self::root();

        $html = (string) preg_replace_callback('#(<img\b[^>]*?\bsrc\s*=\s*")(Attachments[\\\\/][^"]+)("[^>]*>)#i', static function ($m) use ($root, &$warnings) {
            $name = rawurldecode((string) preg_replace('#^Attachments[\\\\/]#i', '', $m[2]));
            if ($root === null) {
                $warnings[] = 'вложение «' . $name . '» не взято: не выбран или не подключён сетевой диск с файлами МИС (настройка misdoc.media_share)';

                return $m[0];
            }
            try {
                $uri = self::dataUri($root, $name);
            } catch (\Throwable $e) {
                $warnings[] = 'вложение «' . $name . '»: ' . $e->getMessage();

                return $m[0];
            }
            // «height:100%px» у МИС — не размер, object-fit dompdf понимает как обрезку: высота — по пропорциям картинки
            $tag = (string) preg_replace('/(height\s*:\s*100%px|object-fit\s*:[^;"]*|object-position\s*:[^;"]*);?/i', '', $m[1] . $uri . $m[3]);

            return (string) preg_replace('/^<img\b/i', '<img data-misdoc-att="1"', $tag);
        }, $html);

        // «&nbsp;» сразу за картинкой страницы: dompdf тогда сдвигает картинку вверх за край страницы
        return (string) preg_replace('#(<img data-misdoc-att="1"[^>]*>)(?:\s|&nbsp;|\x{00A0})+#u', '$1', $html);
    }

    /** Картинка вложения как data: (`<ГГГГММДД>_<guid>_<имя>` в папке своего дня). */
    public static function dataUri(string $root, string $name): string
    {
        if (!preg_match('/^(\d{8})_[0-9a-f-]{36}_(.+)$/i', $name, $p) || str_contains($name, '/') || str_contains($name, '..')) {
            throw new \RuntimeException('непонятное имя файла');
        }
        $dir = $root . '/' . substr($p[1], 0, 6) . '/' . $p[1] . '/Attachments';
        $file = $dir . '/' . $name;
        if (is_file($file)) {
            return MisDocCache::get('media:' . $file . ':' . filemtime($file), static function () use ($file): string {
                $bin = (string) file_get_contents($file);
                $jpeg = str_starts_with($bin, "\xFF\xD8\xFF");
                $out = DoctorEleksSource::flatten($bin, $jpeg) ?? throw new \RuntimeException('не картинка');

                return 'data:image/' . ($jpeg ? 'jpeg' : 'png') . ';base64,' . base64_encode($out);
            });
        }
        // страница PDF-вложения: Page<N><имя>.png ← <ГГГГММДД>_<guid>_<имя>.pdf
        if (!preg_match('/^Page(\d+)(.+)\.\w+$/i', $p[2], $pg)) {
            throw new \RuntimeException('файла нет в ' . $dir);
        }
        $pdfs = array_values(array_filter(glob($dir . '/*_' . self::globEscape($pg[2]) . '.pdf') ?: [], 'is_file'));
        if ($pdfs === []) {
            throw new \RuntimeException('нет ни картинки, ни PDF «' . $pg[2] . '.pdf» в ' . $dir);
        }
        $pdf = $pdfs[0]; // в один день у документа одно вложение с таким именем; несколько — берётся первое
        $page = (int) $pg[1] + 1;

        return MisDocCache::get('media:' . $pdf . ':' . filemtime($pdf) . ':' . $page, static fn (): string => 'data:image/png;base64,' . base64_encode(self::pdfPage($pdf, $page)));
    }

    /** Страница PDF → PNG 150 dpi (poppler-utils). */
    private static function pdfPage(string $pdf, int $page): string
    {
        $bin = null;
        foreach (['/usr/bin/pdftoppm', '/usr/local/bin/pdftoppm'] as $b) {
            if (is_executable($b)) {
                $bin = $b;
                break;
            }
        }
        if ($bin === null) {
            throw new \RuntimeException('на сервере нет poppler-utils (apt install poppler-utils)');
        }
        $tmp = sys_get_temp_dir() . '/misdoc-' . bin2hex(random_bytes(6));
        try {
            $p = new Process([$bin, '-png', '-r', '150', '-f', (string) $page, '-l', (string) $page, '-singlefile', $pdf, $tmp], null, null, null, 60);
            $p->run();
            if (!$p->isSuccessful() || !is_file($tmp . '.png')) {
                throw new \RuntimeException('страница ' . $page . ' не получена: ' . mb_strimwidth(trim($p->getErrorOutput()), 0, 200, '…'));
            }

            return (string) file_get_contents($tmp . '.png');
        } finally {
            @unlink($tmp . '.png');
        }
    }

    private static function globEscape(string $s): string
    {
        return (string) preg_replace('/([*?\[\]\\\\])/', '\\\\$1', $s);
    }
}
