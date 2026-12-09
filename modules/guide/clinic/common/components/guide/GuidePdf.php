<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\cabinet\BookletFile;
use common\components\cabinet\CabinetActionException;
use common\components\portal\Branding;
use yii\helpers\Html;

/**
 * Инструкция файлом для письма: PDF (dompdf, как буклет) или JPG (страницы PDF одной картинкой). Блок помощи повторяется внизу каждой страницы
 * (position: fixed в нижнем поле страницы); страницы делит строка «===» текста.
 */
final class GuidePdf
{
    /** @return array{data:string,name:string,mime:string} */
    public static function file(string $lang, string $format = 'pdf'): array
    {
        $lang = Guide::lang($lang);
        $pdf = self::pdf($lang);
        $base = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('/[^\p{L}\p{N} ._-]+/u', ' ', Guide::title($lang)))) ?: 'guide';
        $base = mb_substr($base, 0, 60);
        if ($format === 'jpg') {
            return ['data' => BookletFile::jpg($pdf), 'name' => $base . '.jpg', 'mime' => 'image/jpeg'];
        }

        return ['data' => $pdf, 'name' => $base . '.pdf', 'mime' => 'application/pdf'];
    }

    public static function pdf(string $lang): string
    {
        if (!class_exists(\Dompdf\Dompdf::class)) {
            throw new CabinetActionException(\Yii::t('medadmin', 'PDF не собрать: на сервере нет библиотеки dompdf (обновите набор установки — composer).'));
        }
        $opts = new \Dompdf\Options();
        $opts->set('defaultFont', 'DejaVu Sans');
        $opts->set('isRemoteEnabled', false);
        $opts->set('isHtml5ParserEnabled', true);
        $opts->set('chroot', [sys_get_temp_dir()]);
        $tmp = sys_get_temp_dir() . '/dompdf-' . getmypid();
        @mkdir($tmp, 0700, true);
        $opts->set('tempDir', $tmp);
        $opts->set('fontCache', $tmp);
        $d = new \Dompdf\Dompdf($opts);
        $d->setPaper('A4', 'portrait');
        $d->loadHtml(self::html($lang), 'UTF-8');
        $d->render();

        return (string) $d->output();
    }

    /** Разметка для dompdf (без flex): блок помощи — fixed в нижнем поле, поэтому он на каждой странице. */
    public static function html(string $lang): string
    {
        $portal = GuideSheets::portalUrl();
        $help = Guide::help($lang, $portal);
        $logo = Branding::logo();
        $logoSrc = $logo !== null && in_array($logo['mime'], ['image/png', 'image/jpeg', 'image/gif'], true)
            ? 'data:' . $logo['mime'] . ';base64,' . base64_encode((string) file_get_contents($logo['path'])) : null;
        $pages = Guide::pages($lang, $portal) ?: [''];
        $bottom = $help !== '' ? 42 : 14;
        ob_start();
        ?><!doctype html><html><head><meta charset="utf-8"><style>
@page { margin: 13mm 14mm <?= $bottom ?>mm; }
body { font-family: "DejaVu Sans", sans-serif; font-size: 9.6pt; line-height: 1.3; color: #1d2a2a; }
.head { width: 100%; border-bottom: 2px solid #12936f; padding-bottom: 6px; margin-bottom: 8px; }
.head td { vertical-align: middle; border: 0; padding: 0; }
.title { font-size: 14pt; font-weight: bold; color: #0b7a5d; }
h1 { font-size: 14pt; color: #0b7a5d; margin: 0 0 6px; }
h2 { font-size: 12pt; color: #0b7a5d; margin: 10px 0 4px; }
h3 { font-size: 10.2pt; margin: 7px 0 2px; }
p { margin: 0 0 4px; }
ol, ul { margin: 0 0 4px; padding-left: 18px; }
li { margin: 0 0 1.5px; }
em { font-style: normal; color: #4b5a5a; }
table { border-collapse: collapse; } th, td { border: 1px solid #c9ddd7; padding: 2px 5px; }
.page + .page { page-break-before: always; }
.help { position: fixed; left: 0; right: 0; bottom: -<?= $bottom - 10 ?>mm; border: 1px solid #12936f; border-radius: 6px; padding: 6px 10px; }
.help h1, .help h2, .help h3 { margin: 0 0 3px; font-size: 11pt; color: #0b7a5d; }
.help p { margin: 0; }
</style></head><body>
<?php if ($help !== ''): ?><div class="help"><?= $help ?></div><?php endif; ?>
<?php foreach ($pages as $i => $body): ?>
<div class="page">
<?php if ($i === 0): ?><table class="head"><tr>
    <?php if ($logoSrc !== null): ?><td style="width:1%;padding-right:12px"><img src="<?= Html::encode($logoSrc) ?>" style="max-height:44px;max-width:170px" alt=""></td><?php endif; ?>
    <td class="title"><?= Html::encode(Guide::title($lang)) ?></td>
</tr></table><?php endif; ?>
<?= $body ?>
</div>
<?php endforeach; ?>
</body></html>
<?php

        return (string) ob_get_clean();
    }
}
