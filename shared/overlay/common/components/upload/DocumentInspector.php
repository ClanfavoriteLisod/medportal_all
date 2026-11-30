<?php

declare(strict_types=1);

namespace common\components\upload;

use common\components\i18n\Tr;

/**
 * Проверка документа, присланного пациентом (выписка, анализы, фото страницы): тип определяется по СОДЕРЖИМОМУ, а не по расширению.
 * Допускаются PDF, JPEG, PNG. Отклоняются: подмена типа, зашифрованные PDF, PDF с активным содержимым (скрипты, запуск программ, вложенные файлы),
 * слишком большие картинки (защита от «бомб» распаковки — размеры читаются из заголовка, пиксели не декодируются), слишком много страниц.
 */
final class DocumentInspector
{
    public const DEFAULTS = ['max_bytes' => 20 * 1048576, 'max_pages' => 30, 'max_pixels' => 100000000, 'max_side' => 20000];
    private const ACTIVE = ['/JavaScript', '/JS', '/Launch', '/EmbeddedFile', '/RichMedia', '/SubmitForm', '/ImportData'];

    /**
     * @param array<string,int> $limits
     * @return array{ok:bool,errors:string[],warnings:string[],type:?string,pages:int,width:?int,height:?int,size:int}
     */
    public static function inspect(string $path, array $limits = []): array
    {
        $L = $limits + self::DEFAULTS;
        $r = ['ok' => false, 'errors' => [], 'warnings' => [], 'type' => null, 'pages' => 0, 'width' => null, 'height' => null, 'size' => 0];
        if (!is_file($path)) {
            $r['errors'][] = Tr::src('Файл не найден.');

            return $r;
        }
        $size = (int) filesize($path);
        $r['size'] = $size;
        if ($size <= 0) {
            $r['errors'][] = Tr::src('Файл пуст.');

            return $r;
        }
        if ($size > $L['max_bytes']) {
            $r['errors'][] = Tr::fmt('Файл больше допустимых {mb} МБ.', ['mb' => round($L['max_bytes'] / 1048576)]);

            return $r;
        }
        $head = (string) file_get_contents($path, false, null, 0, 16);
        if (str_starts_with($head, '%PDF-')) {
            $r['type'] = 'pdf';
            self::pdf($path, $size, $L, $r);
        } elseif (str_starts_with($head, "\xFF\xD8\xFF") || str_starts_with($head, "\x89PNG\r\n\x1A\n")) {
            $r['type'] = str_starts_with($head, "\xFF\xD8") ? 'jpeg' : 'png';
            self::image($path, $L, $r);
        } elseif (strlen($head) >= 12 && substr($head, 4, 4) === 'ftyp') {
            $r['errors'][] = Tr::src('Формат HEIC/HEIF (iPhone) не принимается: сохраните фото как JPEG или отправьте PDF.');
        } else {
            $r['errors'][] = Tr::src('Допускаются только PDF, JPEG и PNG (тип определён по содержимому файла).');
        }
        $r['ok'] = $r['errors'] === [];

        return $r;
    }

    private static function image(string $path, array $L, array &$r): void
    {
        $info = @getimagesize($path);
        if ($info === false || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            $r['errors'][] = Tr::src('Картинка повреждена или не читается.');

            return;
        }
        [$w, $h] = [(int) $info[0], (int) $info[1]];
        $r['width'] = $w;
        $r['height'] = $h;
        $r['pages'] = 1;
        if ($w < 1 || $h < 1 || $w > $L['max_side'] || $h > $L['max_side'] || $w * $h > $L['max_pixels']) {
            $r['errors'][] = Tr::fmt('Слишком большая картинка: {w}×{h} (допустимо до {mp} млн пикселей).', ['w' => $w, 'h' => $h, 'mp' => (int) ($L['max_pixels'] / 1000000)]);
        } elseif ($w < 400 || $h < 400) {
            $r['warnings'][] = Tr::src('Очень маленькое изображение: текст может быть нечитаемым.');
        }
    }

    private static function pdf(string $path, int $size, array $L, array &$r): void
    {
        $body = (string) file_get_contents($path);
        if (!str_contains(substr($body, -2048), '%%EOF')) {
            $r['warnings'][] = Tr::src('PDF без корректного конца файла — возможно, он не дозагрузился.');
        }
        if (str_contains($body, '/Encrypt')) {
            $r['errors'][] = Tr::src('PDF защищён паролем: отправьте файл без пароля.');

            return;
        }
        foreach (self::ACTIVE as $marker) {
            if (preg_match('/' . preg_quote($marker, '/') . '(?![A-Za-z])/', $body) === 1) {
                $r['errors'][] = Tr::fmt('PDF содержит активное содержимое ({marker}): сохраните документ как обычный PDF или отправьте фото страниц.', ['marker' => ltrim($marker, '/')]);

                return;
            }
        }
        $pages = preg_match_all('#/Type\s*/Page(?![A-Za-z])#', $body);
        if (preg_match_all('#/Count\s+(\d+)#', $body, $m) > 0) {
            $pages = max($pages, (int) max($m[1]));
        }
        $r['pages'] = $pages;
        if ($pages < 1) {
            $r['errors'][] = Tr::src('В PDF не найдено страниц (файл повреждён).');
        } elseif ($pages > $L['max_pages']) {
            $r['errors'][] = Tr::fmt('В PDF {pages} страниц — больше допустимых {max}.', ['pages' => $pages, 'max' => $L['max_pages']]);
        }
    }
}
