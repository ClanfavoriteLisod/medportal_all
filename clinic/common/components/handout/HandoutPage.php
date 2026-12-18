<?php
// namespace common\components\handout

declare(strict_types=1);

namespace common\components\handout;

use common\components\cabinet\BookletSheet;
use common\components\portal\Branding;
use common\models\Patient;
use Yii;
use yii\helpers\Html;
use Medportal\Templates\HandoutException;

/**
 * Вёрстка документов окна «Печать и отправка»: лист A4 (поля 14 мм) — шапка (логотип, телефоны клиники и личного администратора) на первом листе,
 * содержимое плагина, низ листа (HandoutDoc::foot) прижат к низу каждого листа. Одна разметка для страницы печати в браузере, PDF через Chromium и dompdf;
 * отличается только то, как прижат низ: flex (браузер, Chromium) или position: fixed в нижнем поле страницы (dompdf).
 */
final class HandoutPage
{
    public const LANGS = ['uk-UA' => 'UK', 'ru-RU' => 'RU', 'en-US' => 'EN'];

    /** Общие стили листа (все движки; без flex — его добавляют flexStyle() для браузера и Chromium). */
    private const BASE = <<<'CSS'
* { box-sizing: border-box; }
body { margin: 0; color: #1b2a26; font-family: Arial, Helvetica, "DejaVu Sans", sans-serif; font-size: 10.5pt; line-height: 1.35; }
.ho-head { width: 100%; border-collapse: collapse; border-bottom: 2.5px solid #0f9d78; margin-bottom: 8px; }
.ho-head td { vertical-align: middle; padding: 0 0 7px; border: 0; }
.ho-head img { max-height: 16mm; max-width: 60mm; }
.ho-contacts { text-align: right; font-size: 9.5pt; line-height: 1.3; }
.ho-contacts .lbl { font-size: 8.5pt; color: #6a7a74; }
.ho-contacts strong { font-size: 10.5pt; color: #0b7a5d; }
.ho-foot { padding-top: 6px; }
.ho-foot > :first-child { margin-top: 0; }
.ho-foot > :last-child { margin-bottom: 0; }
CSS;

    /** Лист для браузера и Chromium: высота печатной области A4, низ прижат flex. */
    private const FLEX = <<<'CSS'
@page { size: A4; margin: 14mm; }
.ho-page { display: flex; flex-direction: column; height: 264mm; overflow: hidden; }
/* при печати лист — ровно печатная область страницы (100vh в печати Chrome — высота области): бумага принтера может быть не A4 (Letter),
   поля могут поменять в окне печати — с фиксированной высотой лист тогда переносился и печаталась лишняя страница */
@media print { .ho-page { height: calc(100vh - 1mm); } }
.ho-body { flex: 0 1 auto; }
.ho-foot { margin-top: auto; }
CSS;

    /** Предпросмотр и печать в браузере: панель с языками и «Печать», листы как бумага; в окне листы уменьшаются, чтобы помещаться целиком. */
    private const SCREEN = <<<'CSS'
html { background: #eef1f0; }
.bar { position: sticky; top: 0; z-index: 2; max-width: 210mm; margin: 0 auto; padding: 10px 0; display: flex; align-items: center; justify-content: flex-end; gap: 10px; background: #eef1f0; font: 15px/1.4 Arial, sans-serif; }
.bar button { font: inherit; padding: .45rem 1.1rem; border: 0; border-radius: 8px; background: #0f9d78; color: #fff; cursor: pointer; }
.bar .langs { display: inline-flex; gap: 4px; }
.bar .langs button { padding: .4rem .8rem; background: #fff; color: #0b7a5d; border: 1.5px solid #0f9d78; }
.bar .langs button.on { background: #0f9d78; color: #fff; }
.bar .att { display: inline-flex; align-items: center; gap: 6px; margin-right: auto; color: #0b7a5d; cursor: pointer; }
.bar .att + .att { margin-right: 0; }
.bar .att input { width: 18px; height: 18px; accent-color: #0f9d78; }
.sheet { width: 210mm; margin: 0 auto 12px; padding: 14mm; background: #fff; box-shadow: 0 2px 12px rgba(0,0,0,.08); }
.sheet[hidden] { display: none; }
@media screen { .ho-page { overflow: visible; } }
@media print { html { background: #fff; } .bar { display: none; } .sheet { width: auto; margin: 0; padding: 0; box-shadow: none; zoom: 1 !important; } .sheet:not(.ho-first) { break-before: page; } }
CSS;

    private const JS = <<<'JS'
(function () {
  var sheets = document.querySelectorAll('.sheet'), btns = document.querySelectorAll('.langs button'), atts = document.querySelectorAll('.bar .att input'), lang = document.body.getAttribute('data-lang');
  var framed = window.parent !== window;
  function visible(s) { var a = s.getAttribute('data-att'); return s.getAttribute('data-lang') === lang && (!a || document.body.classList.contains('att-' + a)); }
  function show() {
    var first = true;
    for (var i = 0; i < sheets.length; i++) {
      var v = visible(sheets[i]);
      sheets[i].hidden = !v;
      sheets[i].classList.toggle('ho-first', v && first);
      if (v) { first = false; }
    }
    for (var j = 0; j < btns.length; j++) { btns[j].className = btns[j].getAttribute('data-lang') === lang ? 'on' : ''; }
    document.documentElement.lang = lang.slice(0, 2);
    fit();
  }
  // предпросмотр в модальном окне (страница во фрейме): лист уменьшается по ширине окна; при печати масштаб не действует
  function fit() {
    if (!framed) { return; }
    for (var i = 0; i < sheets.length; i++) {
      if (sheets[i].hidden) { continue; }
      sheets[i].style.zoom = 1;
      var k = Math.min(1, (window.innerWidth - 24) / sheets[i].offsetWidth);
      sheets[i].style.zoom = k > 0 ? k : 1;
    }
  }
  for (var k = 0; k < btns.length; k++) { btns[k].addEventListener('click', function () { lang = this.getAttribute('data-lang'); document.body.setAttribute('data-lang', lang); show(); }); }
  for (var a = 0; a < atts.length; a++) { atts[a].addEventListener('change', function () { document.body.classList.toggle('att-' + this.getAttribute('data-att'), this.checked); show(); }); }
  // «Печать»: отметка в журнале пациента (распечатан), затем печать браузера
  var pb = document.querySelector('.bar .print');
  if (pb) {
    pb.addEventListener('click', function () {
      var url = pb.getAttribute('data-printed');
      if (url) {
        var b = new FormData(); b.append(pb.getAttribute('data-csrf-param'), pb.getAttribute('data-csrf'));
        try { fetch(url, { method: 'POST', credentials: 'same-origin', body: b, keepalive: true }).catch(function () {}); } catch (e) {}
      }
      window.print();
    });
  }
  window.addEventListener('resize', fit);
  window.addEventListener('load', fit);
  show();
})();
JS;

    /**
     * Страница печати: листы документа на трёх языках (выбран $lang), переключатели приложений (attachable) — их листы после листов документа.
     */
    public static function page(string $type, HandoutDoc $doc, Patient $patient, array $ctx, string $lang, string $printedUrl = ''): string
    {
        $h = static fn (?string $s): string => Html::encode((string) $s);
        $attach = [];
        foreach (Handout::attachable($type) as $t => $a) {
            try {
                $attach[$t] = [$a, $a->context($patient, [])];
            } catch (HandoutException) {
                // приложить нечего — переключателя нет
            }
        }
        $styles = [$doc->style()];
        $on = []; // приложения, включённые по умолчанию для печати: галочка отмечена, листы показаны
        $mailAttach = []; // приложения для панели отправки на почту (галочки рисует handout.js; отмечены — по настройке «окно отправки»)
        foreach ($attach as $t => [$a]) {
            $styles[] = $a->style();
            if ($a->attachDefault(HandoutDoc::ATTACH_PRINT)) {
                $on[] = 'att-' . $t;
            }
            $mailAttach[] = ['t' => $t, 'label' => (string) ($a->labels()['attach'] ?? $a->labels()['title']), 'auto' => $a->attachDefault(HandoutDoc::ATTACH_SEND)];
        }
        ob_start();
        ?><!doctype html>
<html lang="<?= $h(substr($lang, 0, 2)) ?>" translate="no">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $h($doc->title($ctx, $lang)) ?></title>
<style>
<?= self::BASE ?>
<?= self::FLEX ?>
<?= self::SCREEN ?>
<?= implode("\n", array_unique($styles)) ?>
</style>
</head>
<body data-lang="<?= $h($lang) ?>"<?= $on !== [] ? ' class="' . $h(implode(' ', $on)) . '"' : '' ?>>
<?php if ($mailAttach !== []): ?><script type="application/json" id="ho-mail-attach"><?= json_encode($mailAttach, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script><?php endif; ?>
<div class="bar">
    <?php foreach ($attach as $t => [$a]): ?><label class="att"><input type="checkbox" data-att="<?= $h($t) ?>"<?= $a->attachDefault(HandoutDoc::ATTACH_PRINT) ? ' checked' : '' ?>> <?= $h($a->labels()['attach'] ?? $a->labels()['title']) ?></label><?php endforeach; ?>
    <span class="langs"><?php foreach (self::LANGS as $code => $label): ?><button type="button" data-lang="<?= $h($code) ?>"<?= $code === $lang ? ' class="on"' : '' ?>><?= $h($label) ?></button><?php endforeach; ?></span>
    <button type="button" class="print" data-printed="<?= $h($printedUrl) ?>" data-csrf-param="<?= $h(Yii::$app->request->csrfParam) ?>" data-csrf="<?= $h(Yii::$app->request->getCsrfToken()) ?>"><?= $h(Yii::t('medadmin', 'Печать')) ?></button>
</div>
<?php foreach (self::LANGS as $code => $unused): ?>
<?php foreach (self::sheets($doc, $patient, $ctx, $code, true) as $sheet): ?>
<div class="sheet" data-lang="<?= $h($code) ?>"<?= $code !== $lang ? ' hidden' : '' ?>><?= $sheet ?></div>
<?php endforeach; ?>
<?php foreach ($attach as $t => [$a, $actx]): ?><?php foreach (self::sheets($a, $patient, $actx, $code, true) as $sheet): ?>
<div class="sheet" data-lang="<?= $h($code) ?>" data-att="<?= $h($t) ?>" hidden><?= $sheet ?></div>
<?php endforeach; ?><?php endforeach; ?>
<?php endforeach; ?>
<script>
<?= self::JS ?>
</script>
</body>
</html>
<?php

        return (string) ob_get_clean();
    }

    /**
     * Предпросмотр листов для редактора текста документа (backend): готовые страницы и низ листа, как при печати; шапка — логотип, телефоны клиники
     * и пример личного администратора (пациента нет). Лист, на который текст не помещается, помечается (печать обрежет низ).
     *
     * @param string[] $pages HTML страниц (без шапки)
     */
    public static function draft(array $pages, string $foot, string $style, string $lang, bool $withHead = true): string
    {
        $t = static fn (string $ru, array $p = []): string => \common\components\i18n\PortalLang::t($ru, $p, $lang);
        $phones = array_values(array_filter(array_map('trim', explode(',', (string) Yii::$app->settings->get('portal.phones')))));
        $head = self::headOf(BookletSheet::contacts(['phones' => $phones, 'admin' => ['name' => 'Петренко Олена', 'phone' => '+380 44 000 00 00']], $t));
        $sheets = '';
        foreach ($pages ?: [''] as $i => $body) {
            $sheets .= '<div class="sheet"><div class="ho-page">' . ($i === 0 && $withHead ? $head : '') . '<div class="ho-body">' . $body . '</div>'
                . ($foot !== '' ? '<div class="ho-foot">' . $foot . '</div>' : '') . '</div><div class="ho-num">' . ($i + 1) . '</div></div>';
        }
        $css = self::BASE . "\n" . self::FLEX . "\n" . <<<'CSS'
html { background: #e7ebea; }
body { padding: 12px 0; }
.sheet { position: relative; width: 210mm; margin: 0 auto 14px; padding: 14mm; background: #fff; box-shadow: 0 2px 12px rgba(0,0,0,.1); }
.ho-page { overflow: visible; }
.ho-num { position: absolute; right: 6mm; bottom: 4mm; font: 9pt Arial, sans-serif; color: #9aa7a3; }
.sheet.over { outline: 3px solid #d9534f; }
.sheet.over::before { content: attr(data-over); position: absolute; left: 0; right: 0; top: -1px; transform: translateY(-100%); background: #d9534f; color: #fff; font: 600 10pt Arial, sans-serif; padding: 3px 8px; }
.sheet.over { margin-top: 30px; }
.gd-cond { border: 2px dashed #0f9d78; border-radius: 6px; padding: 1mm 3mm 1mm; margin: 2mm 0; }
.gd-cond.gd-off { border-color: #c9a227; background: repeating-linear-gradient(135deg, #fffdf3, #fffdf3 8px, #fbf5dc 8px, #fbf5dc 16px); }
.gd-cond.gd-off > :not(.gd-cond-label) { opacity: .55; }
.gd-cond-label { font: 600 8.5pt Arial, sans-serif; color: #0b7a5d; margin: 0 0 1mm; }
.gd-off > .gd-cond-label { color: #8a6d00; }
.tpl-b { cursor: pointer; }
.tpl-b:hover { outline: 1px dashed #0f9d78; outline-offset: 1px; }
.tpl-b.tpl-sel { outline: 2px solid #0d6efd; outline-offset: 1px; }
CSS;
        $js = <<<'JS'
(function () {
  var sheets = document.querySelectorAll('.sheet');
  function fit() {
    for (var i = 0; i < sheets.length; i++) {
      var s = sheets[i], p = s.querySelector('.ho-page');
      s.style.zoom = 1;
      s.classList.toggle('over', p.scrollHeight > p.clientHeight + 2);
      var k = Math.min(1, (window.innerWidth - 16) / s.offsetWidth);
      s.style.zoom = k > 0 ? k : 1;
    }
  }
  window.addEventListener('resize', fit);
  window.addEventListener('load', fit);
  fit();
  // конструктор: щелчок по блоку выбирает его в редакторе; редактор подсвечивает выбранный
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-tpl-path]');
    if (b && window.parent !== window) { e.preventDefault(); window.parent.postMessage({tplPath: b.getAttribute('data-tpl-path')}, '*'); }
  });
  window.addEventListener('message', function (e) {
    if (!e.data || e.data.tplSelect === undefined) { return; }
    document.querySelectorAll('.tpl-sel').forEach(function (x) { x.classList.remove('tpl-sel'); });
    var el = document.querySelector('[data-tpl-path="' + e.data.tplSelect + '"]');
    if (el) { el.classList.add('tpl-sel'); if (e.data.scroll) { el.scrollIntoView({block: 'nearest'}); } }
  });
})();
JS;
        $over = 'Не помещается на лист — при печати низ обрежется: сократите текст или разделите страницу строкой ===';

        return '<!doctype html><html lang="' . Html::encode(substr($lang, 0, 2)) . '"><head><meta charset="utf-8"><style>' . $css . "\n" . $style . '</style></head><body>'
            . str_replace('<div class="sheet">', '<div class="sheet" data-over="' . Html::encode($over) . '">', $sheets) . '<script>' . $js . '</script></body></html>';
    }

    /** Документ одним HTML для PDF на одном языке: Chromium (flex, как в браузере) или dompdf (низ — fixed в нижнем поле). */
    public static function pdfHtml(HandoutDoc $doc, Patient $patient, array $ctx, string $lang, string $engine): string
    {
        $flex = $engine === 'chrome';
        $sheets = self::sheets($doc, $patient, $ctx, $lang, $flex);
        $foot = $flex ? '' : $doc->foot($ctx, $lang);
        $bottom = $foot === '' ? 14 : 14 + self::footMm($foot);
        $css = self::BASE . "\n" . ($flex ? self::FLEX . "\n.ho-page + .ho-page { break-before: page; }" : "@page { size: A4; margin: 14mm 14mm {$bottom}mm; }\n"
            . 'body { font-family: "DejaVu Sans", sans-serif; font-size: 9.6pt; line-height: 1.3; }' . "\n"
            . ".ho-sheet + .ho-sheet { page-break-before: always; }\n"
            . '.ho-foot { position: fixed; left: 0; right: 0; bottom: -' . ($bottom - 12) . 'mm; }') . "\n" . $doc->style()
            // dompdf: шрифт DejaVu (кириллица) и плотнее строки — после стилей документа, иначе их body (документы конструктора) возвращает размер браузера
            . ($flex ? '' : "\n" . 'body { font-family: "DejaVu Sans", sans-serif; font-size: 9.6pt; line-height: 1.3; }');
        $body = '';
        foreach ($sheets as $s) {
            $body .= $flex ? $s : '<div class="ho-sheet">' . $s . '</div>';
        }

        return '<!doctype html><html lang="' . Html::encode(substr($lang, 0, 2)) . '"><head><meta charset="utf-8"><style>' . $css . '</style></head><body>'
            . ($foot !== '' ? '<div class="ho-foot">' . $foot . '</div>' : '') . $body . '</body></html>';
    }

    /**
     * Листы документа: шапка на первом, содержимое; низ — внутри листа (flex) или отдельно (dompdf: pdfHtml).
     *
     * @return string[]
     */
    private static function sheets(HandoutDoc $doc, Patient $patient, array $ctx, string $lang, bool $withFoot): array
    {
        $foot = $withFoot ? $doc->foot($ctx, $lang) : '';
        $out = [];
        foreach ($doc->pages($ctx, $lang) ?: [''] as $i => $body) {
            $out[] = '<div class="ho-page">' . ($i === 0 && !$doc instanceof HandoutOwnLayout ? self::head($patient, $lang) : '') . '<div class="ho-body">' . $body . '</div>'
                . ($foot !== '' ? '<div class="ho-foot">' . $foot . '</div>' : '') . '</div>';
        }

        return $out;
    }

    private static function head(Patient $patient, string $lang): string
    {
        return self::headOf(BookletSheet::contactRows($patient, $lang));
    }

    /** Шапка первого листа: логотип и строки контактов [подпись, значение]. */
    private static function headOf(array $rows): string
    {
        $h = static fn (?string $s): string => Html::encode((string) $s);
        $logo = Branding::logo();
        $img = $logo !== null && in_array($logo['mime'], ['image/png', 'image/jpeg', 'image/gif'], true)
            ? '<img src="data:' . $h($logo['mime']) . ';base64,' . base64_encode((string) file_get_contents($logo['path'])) . '" alt="">' : '';
        $contacts = '';
        foreach ($rows as $i => [$label, $value]) {
            $contacts .= ($i > 0 ? '<br>' : '') . '<span class="lbl">' . $h($label) . '</span><br><strong>' . $h($value) . '</strong>';
        }

        return '<table class="ho-head"><tr><td>' . $img . '</td><td class="ho-contacts">' . $contacts . '</td></tr></table>';
    }

    /** Высота низа листа для dompdf (мм), по объёму текста: dompdf не меряет fixed-блок заранее. */
    private static function footMm(string $html): int
    {
        $text = trim(strip_tags($html));
        // строки текста — абзацы, заголовки, пункты; обёртки-div (документы конструктора) — не строки, рамка с отступами — ещё одна
        $blocks = max(1, preg_match_all('#<(p|h[1-6]|li)\b#i', $html) + (preg_match('#class="[^"]*\b(t-box|gd-help)\b#', $html) === 1 ? 1 : 0));

        return 6 + 5 * ($blocks + intdiv(mb_strlen($text), 110));
    }
}
