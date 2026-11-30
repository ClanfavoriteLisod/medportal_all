<?php

declare(strict_types=1);

namespace common\components\pacs;

use Yii;

/**
 * Формат сжатия снимков без потерь (настройка archive.recompress). Сжимает Python (dicomtools), внешних программ нет.
 *
 *   формат            кодек
 *   j2k_lossless      j2k
 *   jpegls_lossless   jpegls
 *   rle_lossless      rle
 *
 * Прежние значения jpeg_lossless и dcm4che больше не поддерживаются: миграция выключает сжатие.
 */
final class RecompressFormat
{
    private const FORMATS = [
        'j2k_lossless' => ['codec' => 'j2k', 'name' => 'JPEG 2000'],
        'jpegls_lossless' => ['codec' => 'jpegls', 'name' => 'JPEG-LS'],
        'rle_lossless' => ['codec' => 'rle', 'name' => 'RLE'],
    ];

    /** Включено ли сжатие (настройка не «off» и формат известен). */
    public static function enabled(): bool
    {
        return isset(self::FORMATS[(string) Yii::$app->settings->get('archive.recompress')]);
    }

    /** Кодек формата (j2k | jpegls | rle) или null, если формат неизвестен. */
    public static function codec(string $format): ?string
    {
        return self::FORMATS[$format]['codec'] ?? null;
    }

    /** Название кодека для журнала. */
    public static function codecName(string $codec): string
    {
        foreach (self::FORMATS as $f) {
            if ($f['codec'] === $codec) {
                return $f['name'];
            }
        }

        return $codec;
    }
}
