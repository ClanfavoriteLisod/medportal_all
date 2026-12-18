<?php
// namespace common\components\handout

declare(strict_types=1);

namespace common\components\handout;

use common\components\pdf\HtmlPdf;
use common\components\pdf\PdfException;
use common\models\Patient;
use Yii;
use Medportal\Templates\HandoutException;

/**
 * Документ файлом для письма: PDF движком из настройки модуля (handout.pdf_engine: dompdf или Chromium) или JPG (страницы PDF одной картинкой).
 * Chromium не найден или не справился — PDF собирает dompdf, причина — в журнал приложения.
 */
final class HandoutPdf
{
    public const FORMATS = ['pdf', 'jpg'];

    /**
     * @return array{data:string,name:string,mime:string}
     * @throws HandoutException PDF или JPG не собрать
     */
    public static function file(HandoutDoc $doc, Patient $patient, array $ctx, string $lang, string $format = 'pdf'): array
    {
        $pdf = self::pdf($doc, $patient, $ctx, $lang);
        $base = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', $doc->title($ctx, $lang)))) ?: 'document';
        $base = mb_substr($base, 0, 60);
        if ($format === 'jpg') {
            try {
                return ['data' => HtmlPdf::jpg($pdf), 'name' => $base . '.jpg', 'mime' => 'image/jpeg'];
            } catch (PdfException $e) {
                throw new HandoutException(Yii::t('medadmin', 'JPG не собрать: {error}', ['error' => $e->getMessage()]));
            }
        }

        return ['data' => $pdf, 'name' => $base . '.pdf', 'mime' => 'application/pdf'];
    }

    /** @throws HandoutException */
    public static function pdf(HandoutDoc $doc, Patient $patient, array $ctx, string $lang): string
    {
        if (self::engine() === 'chrome') {
            try {
                return HtmlPdf::chrome(HandoutPage::pdfHtml($doc, $patient, $ctx, $lang, 'chrome'));
            } catch (PdfException $e) {
                Yii::warning('PDF через Chromium не собран, собираю dompdf: ' . $e->getMessage(), 'handout');
            }
        }
        try {
            return HtmlPdf::dompdf(HandoutPage::pdfHtml($doc, $patient, $ctx, $lang, 'dompdf'));
        } catch (PdfException $e) {
            throw new HandoutException(Yii::t('medadmin', 'PDF не собрать: {error}', ['error' => $e->getMessage()]));
        }
    }

    public static function engine(): string
    {
        $e = (string) (Yii::$app->settings->get('handout.pdf_engine') ?? 'dompdf');

        return in_array($e, HtmlPdf::ENGINES, true) ? $e : 'dompdf';
    }
}
