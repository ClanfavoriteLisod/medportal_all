<?php

declare(strict_types=1);

namespace common\components\upload;

use common\components\i18n\Tr;

/**
 * Приведение документа пациента к одному аккуратному PDF (режим «нормализация», настройка upload.doc_mode):
 *  - фото/скан (JPEG, PNG): поворот по EXIF, удаление метаданных (GPS, модель телефона), уменьшение до 2339 px по большей стороне (A4 при 200 dpi),
 *    бесцветные страницы (текст) — в оттенки серого с автоконтрастом, цветные (печати, подписи) сохраняют цвет;
 *  - PDF: каждая страница перерисовывается в картинку (poppler) и собирается заново — скрипты, вложения, формы и шрифты не переносятся.
 * Требуются ImageMagick (convert) и poppler-utils (pdftoppm); без них режим недоступен. Обрезка фона/выравнивание перспективы не выполняются.
 * Картинки читаются с явным указанием формата (JPEG:/PNG:), чтобы ImageMagick не «угадывал» формат и не вызывал посторонние декодеры.
 */
final class DocumentNormalizer
{
    public const MAX_SIDE = 2339;
    private const LIMITS = ['-limit', 'memory', '256MiB', '-limit', 'map', '512MiB', '-limit', 'disk', '1GiB', '-limit', 'time', '60', '-limit', 'thread', '1'];

    public static function available(): bool
    {
        return ProcessRunner::which('convert') !== null && ProcessRunner::which('pdftoppm') !== null;
    }

    /** Аргументы ImageMagick для одной картинки → одностраничный PDF. @return string[] */
    public static function imageCommand(string $convert, string $in, string $type, string $out, bool $gray): array
    {
        $fmt = $type === 'png' ? 'PNG' : 'JPEG';
        $cmd = array_merge([$convert], self::LIMITS, [$fmt . ':' . $in, '-auto-orient', '-strip', '-resize', self::MAX_SIDE . 'x' . self::MAX_SIDE . '>']);
        if ($gray) {
            $cmd = array_merge($cmd, ['-colorspace', 'Gray', '-normalize']);
        }

        return array_merge($cmd, ['-background', 'white', '-alpha', 'remove', '-alpha', 'off', '-units', 'PixelsPerInch', '-density', '200', '-compress', 'jpeg', '-quality', '82', 'PDF:' . $out]);
    }

    /** @return string[] страницы PDF → JPEG-файлы с префиксом (pdftoppm) */
    public static function pdfCommand(string $pdftoppm, string $in, string $prefix, int $maxPages): array
    {
        return [$pdftoppm, '-r', '150', '-jpeg', '-jpegopt', 'quality=82', '-f', '1', '-l', (string) $maxPages, $in, $prefix];
    }

    /**
     * @return array{ok:bool,error:?string,pages:int,size:int}
     */
    public static function normalize(string $in, string $type, string $outPdf, int $maxPages = 30, int $maxOutBytes = 15 * 1048576): array
    {
        $convert = ProcessRunner::which('convert');
        $pdftoppm = ProcessRunner::which('pdftoppm');
        if ($convert === null || $pdftoppm === null) {
            return self::fail(Tr::src('На сервере клиники нет ImageMagick (convert) или poppler-utils (pdftoppm).'));
        }
        $work = \common\components\storage\WorkDir::tmp() . '/docnorm-' . bin2hex(random_bytes(6));
        if (!@mkdir($work, 0700)) {
            return self::fail(Tr::src('Не удалось создать временный каталог.'));
        }
        try {
            if ($type === 'pdf') {
                $r = ProcessRunner::run(self::pdfCommand($pdftoppm, $in, $work . '/p', $maxPages), 120);
                $pages = glob($work . '/p-*.jpg') ?: [];
                sort($pages, SORT_NATURAL);
                if ($r['code'] !== 0 || $pages === []) {
                    return self::fail(Tr::fmt('PDF не удалось обработать: {error}', ['error' => self::short($r)]));
                }
                $page = array_map(static fn($p) => ['path' => $p, 'type' => 'jpeg'], $pages);
            } elseif (in_array($type, ['jpeg', 'png'], true)) {
                $page = [['path' => $in, 'type' => $type]];
            } else {
                return self::fail(Tr::fmt('Неподдерживаемый тип: {type}', ['type' => $type]));
            }
            $pdfs = [];
            foreach ($page as $i => $p) {
                $out = $work . '/o' . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . '.pdf';
                $r = ProcessRunner::run(self::imageCommand($convert, $p['path'], $p['type'], $out, self::isGray($convert, $p['path'], $p['type'])), 90);
                if ($r['code'] !== 0 || !is_file($out)) {
                    return self::fail(Tr::fmt('Страницу {n} не удалось обработать: {error}', ['n' => $i + 1, 'error' => self::short($r)]));
                }
                $pdfs[] = $out;
            }
            if (count($pdfs) === 1) {
                $ok = @copy($pdfs[0], $outPdf);
            } else {
                $r = ProcessRunner::run(array_merge([$convert], self::LIMITS, $pdfs, ['PDF:' . $outPdf]), 120);
                $ok = $r['code'] === 0 && is_file($outPdf);
            }
            if (!$ok || !is_file($outPdf) || !str_starts_with((string) file_get_contents($outPdf, false, null, 0, 5), '%PDF-')) {
                return self::fail(Tr::src('Не удалось собрать итоговый PDF.'));
            }
            $size = (int) filesize($outPdf);
            if ($size > $maxOutBytes) {
                @unlink($outPdf);

                return self::fail(Tr::fmt('Итоговый PDF больше {mb} МБ.', ['mb' => round($maxOutBytes / 1048576)]));
            }

            return ['ok' => true, 'error' => null, 'pages' => count($pdfs), 'size' => $size];
        } finally {
            foreach (glob($work . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($work);
        }
    }

    /** Страница бесцветная (текст на белом/жёлтом фоне)? Средняя насыщенность уменьшенной копии ниже порога. */
    private static function isGray(string $convert, string $path, string $type): bool
    {
        $cmd = array_merge([$convert], self::LIMITS, [($type === 'png' ? 'PNG:' : 'JPEG:') . $path, '-auto-orient', '-resize', '64x64!', '-colorspace', 'HSL', '-channel', 'G', '-separate', '-format', '%[fx:mean]', 'info:']);
        $r = ProcessRunner::run($cmd, 30);

        return $r['code'] === 0 && is_numeric(trim($r['out'])) && (float) trim($r['out']) < 0.12;
    }

    private static function short(array $r): string
    {
        return $r['timeout'] ? 'перевищено час обробки' : mb_strimwidth(trim(preg_replace('/\s+/', ' ', $r['err'] ?: $r['out'])), 0, 200, '…');
    }

    private static function fail(string $e): array
    {
        return ['ok' => false, 'error' => $e, 'pages' => 0, 'size' => 0];
    }
}
