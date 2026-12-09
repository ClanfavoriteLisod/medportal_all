<?php
// namespace common\components\guide

declare(strict_types=1);

namespace common\components\guide;

use common\components\cabinet\Booklet;
use common\components\portal\Branding;
use common\models\PortalServer;
use Yii;
use yii\helpers\Html;

/**
 * Печатные листы инструкции (клиника): шапка с логотипом и заголовком на первом листе, текст листа, блок помощи прижат к низу каждого листа.
 * Те же листы — на странице «Инструкция» (кнопка в карточке пациента) и в приложении к буклету входа.
 */
final class GuideSheets
{
    /** Стили листов (страница буклета: шрифт и рамка листа — Booklet::STYLE; печать — A4, поля 14 мм). */
    public const STYLE = <<<'CSS'
.gd { font-size: 14px; line-height: 1.4; }
.gd-page { display: flex; flex-direction: column; min-height: 250mm; }
.gd-head { display: flex; align-items: center; gap: 16px; padding-bottom: 8px; margin-bottom: 8px; border-bottom: 3px solid #0f9d78; }
.gd-head img { max-height: 14mm; max-width: 50mm; width: auto; height: auto; display: block; }
.gd-head .gd-title { font-size: 21px; font-weight: 700; color: #0b7a5d; line-height: 1.2; }
.gd h1 { font-size: 20px; margin: 0 0 6px; color: #0b7a5d; }
.gd h2 { font-size: 17px; margin: 14px 0 5px; color: #0b7a5d; }
.gd h2:first-child { margin-top: 4px; }
.gd h3 { font-size: 14.5px; margin: 10px 0 3px; }
.gd p { margin: 0 0 5px; }
.gd ol, .gd ul { margin: 0 0 5px; padding-left: 22px; }
.gd li { margin: 0 0 2px; }
.gd em { font-style: normal; color: #55645f; }
.gd table { border-collapse: collapse; margin: 0 0 6px; }
.gd th, .gd td { border: 1px solid #cfe3dc; padding: 3px 6px; }
.gd-help { margin-top: auto; padding: 8px 12px; border: 1.5px solid #0f9d78; border-radius: 10px; }
.gd-help > :first-child { margin-top: 0; }
.gd-help > :last-child { margin-bottom: 0; }
@media print {
  .sheet.gd-next { break-before: page; }
  .gd { font-size: 10.5pt; line-height: 1.32; }
  .gd-page { height: 266mm; min-height: 0; overflow: hidden; }
  .gd-head .gd-title { font-size: 16pt; }
  .gd h2 { font-size: 13pt; margin: 4mm 0 1.5mm; }
  .gd h3 { font-size: 11pt; margin: 3mm 0 1mm; }
  .gd p, .gd ol, .gd ul { margin-bottom: 1.5mm; }
  .gd li { margin-bottom: .6mm; }
  .gd-help { padding: 2.5mm 4mm; }
}
CSS;

    /** Адрес портала для {portal}: сервер портала клиники (со слешем в конце) или пусто. */
    public static function portalUrl(): string
    {
        $url = rtrim(trim((string) (PortalServer::current()?->url ?? '')), '/');

        return $url === '' ? '' : $url . '/';
    }

    /** @return string[] HTML листов (содержимое `.sheet`) на языке uk-UA, ru-RU или en-US */
    public static function pages(string $lang): array
    {
        $lang = Guide::lang($lang);
        $portal = self::portalUrl();
        $help = Guide::help($lang, $portal);
        $pages = Guide::pages($lang, $portal) ?: [''];
        $out = [];
        foreach ($pages as $i => $body) {
            $head = $i === 0 ? self::head($lang) : '';
            $out[] = '<div class="gd gd-page"><div class="gd-body">' . $head . $body . '</div>'
                . ($help !== '' ? '<div class="gd-help">' . $help . '</div>' : '') . '</div>';
        }

        return $out;
    }

    /** Страница «Инструкция» для печати: листы на трёх языках, переключение и «Печать» — как у буклета. */
    public static function page(string $lang): string
    {
        $lang = Guide::lang($lang);
        $h = static fn (?string $s): string => Html::encode((string) $s);
        $langs = ['uk-UA' => 'UK', 'ru-RU' => 'RU', 'en-US' => 'EN'];
        ob_start();
        ?><!doctype html>
<html lang="<?= $h(substr($lang, 0, 2)) ?>" translate="no">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $h(Guide::title($lang)) ?></title>
<style>
<?= Booklet::STYLE ?>
<?= self::STYLE ?></style>
</head>
<body>
<div class="bar">
    <span class="langs"><?php foreach ($langs as $code => $label): ?><button type="button" data-lang="<?= $h($code) ?>"<?= $code === $lang ? ' class="on"' : '' ?>><?= $h($label) ?></button><?php endforeach; ?></span>
    <button type="button" class="print" onclick="window.print()"><?= $h(Yii::t('medadmin', 'Печать')) ?></button>
</div>
<?php foreach ($langs as $code => $unused): ?>
<?php foreach (self::pages($code) as $i => $page): ?>
<div class="sheet<?= $i > 0 ? ' gd-next' : '' ?>" data-lang="<?= $h($code) ?>"<?= $code !== $lang ? ' hidden' : '' ?>><?= $page ?></div>
<?php endforeach; ?>
<?php endforeach; ?>
<script>
<?= Booklet::LANG_JS ?>
</script>
</body>
</html>
<?php

        return (string) ob_get_clean();
    }

    private static function head(string $lang): string
    {
        $logo = Branding::logo();
        $img = $logo !== null ? '<img src="data:' . Html::encode($logo['mime']) . ';base64,' . base64_encode((string) file_get_contents($logo['path'])) . '" alt="">' : '';

        return '<div class="gd-head">' . $img . '<div class="gd-title">' . Html::encode(Guide::title($lang)) . '</div></div>';
    }
}
