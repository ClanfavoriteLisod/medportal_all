<?php
// namespace common\components\cabinet

declare(strict_types=1);

namespace common\components\cabinet;

use common\components\i18n\PortalLang;
use common\components\i18n\Tr;
use common\components\portal\Branding;
use common\components\sync\AccessKey;
use common\models\Patient;
use common\models\PatientEvent;
use common\models\PortalServer;
use Yii;
use yii\helpers\Html;

/**
 * Буклет с данными для входа в кабинет пациента: страница для печати (логотип клиники, название, QR-код и ссылка входа, адрес портала, логин и временный пароль,
 * памятка). Язык — язык пациента (как письма и SMS). Страница самодостаточна (стили, логотип и генератор QR внутри), поэтому её отдаёт и кабинет
 * (новая вкладка), и API (HTML в ответе — СПА открывает его в новом окне). Содержит пароль и ключ ссылки: ответ нельзя кэшировать; печать пишется в журнал пациента.
 */
final class Booklet
{
    /** Стили страницы буклета (общие для буклета кабинета и буклета исследования). */
    public const STYLE = <<<'CSS'
@page { size: A4; margin: 14mm; }
* { box-sizing: border-box; }
body { margin: 0; background: #eef1f0; color: #1b2a26; font: 15px/1.5 Arial, Helvetica, sans-serif; }
.bar { max-width: 190mm; margin: 12px auto 0; display: flex; justify-content: flex-end; }
.bar { align-items: center; gap: 10px; }
.bar button { font: inherit; padding: .45rem 1.1rem; border: 0; border-radius: 8px; background: #0f9d78; color: #fff; cursor: pointer; }
.langs { display: inline-flex; gap: 4px; }
.langs button { padding: .4rem .8rem; background: #fff; color: #0b7a5d; border: 1.5px solid #0f9d78; }
.langs button.on { background: #0f9d78; color: #fff; }
.sheet[hidden] { display: none; }
.sheet { max-width: 190mm; margin: 12px auto; background: #fff; border-radius: 14px; padding: 12mm 14mm; box-shadow: 0 2px 12px rgba(0,0,0,.08); }
.head { display: flex; align-items: center; justify-content: space-between; gap: 16px; padding-bottom: 10px; border-bottom: 3px solid #0f9d78; }
.head img { max-height: 18mm; max-width: 60mm; width: auto; height: auto; display: block; }
.contacts { text-align: right; font-size: 14px; line-height: 1.35; }
.contacts > div + div { margin-top: 6px; }
.contacts .lbl { font-size: 12px; color: #6a7a74; }
.contacts strong { font-size: 15px; color: #0b7a5d; }
h1 { font-size: 26px; margin: 18px 0 4px; }
.hello { font-size: 16px; margin: 0 0 6px; }
.lead { color: #55645f; margin: 0 0 16px; }
.cols { display: flex; gap: 14px; align-items: stretch; }
.cols.single { justify-content: center; }
.cols.single .box { flex: 0 1 100mm; text-align: center; }
.box { flex: 1 1 0; border: 1.5px solid #cfe3dc; border-radius: 12px; padding: 14px 16px; }
.box h2 { margin: 0 0 8px; font-size: 16px; color: #0b7a5d; }
.box .n { display: inline-block; width: 24px; height: 24px; border-radius: 50%; background: #0f9d78; color: #fff; text-align: center; line-height: 24px; font-size: 14px; margin-right: 6px; }
.qr { width: 46mm; height: 46mm; margin: 8px auto; line-height: 0; }
.qr svg { width: 100%; height: 100%; }
.note { color: #55645f; font-size: 13px; }
.url { word-break: break-all; font: 11px/1.35 "Courier New", monospace; color: #33423d; margin-top: 6px; }
dl { margin: 0; }
dt { font-size: 12px; text-transform: uppercase; letter-spacing: .04em; color: #6a7a74; margin-top: 10px; }
dd { margin: 2px 0 0; font-size: 16px; word-break: break-all; }
dd.pw { font: 700 22px "Courier New", monospace; letter-spacing: .06em; background: #eaf7f2; border: 1.5px dashed #0f9d78; border-radius: 8px; padding: 6px 10px; }
.warn { margin-top: 16px; padding: 10px 14px; background: #fff7e0; border: 1px solid #f0d78a; border-radius: 10px; font-size: 13px; }
.foot { margin-top: 14px; color: #8a9a94; font-size: 12px; display: flex; justify-content: space-between; }
@media print { body { background: #fff; } .bar { display: none; } .sheet { zoom: 1 !important; box-shadow: none; margin: 0; padding: 0; max-width: none; border-radius: 0; } .box, .warn { break-inside: avoid; } }
CSS;

    /** Переключение языка кнопками рядом с «Печать» (общее для обоих буклетов). */
    public const LANG_JS = <<<'JS'
(function () {
  var sheets = document.querySelectorAll('.sheet'), btns = document.querySelectorAll('.langs button');
  function show(code) {
    for (var i = 0; i < sheets.length; i++) { sheets[i].hidden = sheets[i].getAttribute('data-lang') !== code; }
    for (var j = 0; j < btns.length; j++) { btns[j].className = btns[j].getAttribute('data-lang') === code ? 'on' : ''; }
    document.documentElement.lang = code.slice(0, 2);
  }
  // предпросмотр в модальном окне (страница во фрейме): лист уменьшается, чтобы целиком помещаться в окно без прокрутки; при печати масштаб не действует
  var framed = window.parent !== window;
  function fit() {
    if (!framed) { return; }
    var bar = document.querySelector('.bar'), room = window.innerHeight - (bar ? bar.offsetHeight + 12 : 0) - 24;
    for (var i = 0; i < sheets.length; i++) {
      if (sheets[i].hidden) { continue; }
      sheets[i].style.zoom = 1;
      var k = Math.min(1, room / sheets[i].offsetHeight, (window.innerWidth - 24) / sheets[i].offsetWidth);
      sheets[i].style.zoom = k > 0 ? k : 1;
    }
  }
  for (var k = 0; k < btns.length; k++) { btns[k].addEventListener('click', function () { show(this.getAttribute('data-lang')); fit(); }); }
  window.addEventListener('resize', fit);
  window.addEventListener('load', fit);
  fit();
})();
JS;

    /** Переключатели приложений (BookletAttachment) рядом с «Печать» и их листы: печатаются после буклета, каждый с новой страницы. */
    public const ATTACH_STYLE = <<<'CSS'
.bar .att { display: inline-flex; align-items: center; gap: 6px; margin-right: auto; color: #0b7a5d; cursor: pointer; }
.bar .att input { width: 18px; height: 18px; accent-color: #0f9d78; }
@media print { .sheet.att-sheet { break-before: page; } }
CSS;

    /** Переключатель приложения: класс `att-<ключ>` у body показывает его листы; масштаб предпросмотра пересчитывается. */
    public const ATTACH_JS = <<<'JS'
(function () {
  var boxes = document.querySelectorAll('.bar .att input');
  for (var i = 0; i < boxes.length; i++) {
    boxes[i].addEventListener('change', function () {
      document.body.classList.toggle('att-' + this.getAttribute('data-att'), this.checked);
      window.dispatchEvent(new Event('resize'));
    });
  }
})();
JS;

    /**
     * Приложения к буклету входа от включённых модулей (точка cabinet.booklet-attach).
     *
     * @return array<string,BookletAttachment> ключ => приложение
     */
    public static function attachments(): array
    {
        $out = [];
        foreach (\common\modules\ModuleRegistry::extensions(BookletAttachment::POINT) as $key => $ext) {
            if ($ext['enabled'] && is_subclass_of($ext['class'], BookletAttachment::class)) {
                $out[$key] = new $ext['class']();
            }
        }

        return $out;
    }

    /** Готовый HTML буклета на выбранном языке (uk-UA, ru-RU, en-US; не указан — язык пациента). @throws CabinetActionException нет кабинета или нечего печатать (не выдан ни пароль, ни ссылка) */
    /** Данные листа буклета входа (общие для печатной страницы и письма). @return array<string,mixed> */
    public static function data(Patient $patient, \common\models\PatientCabinet $cabinet, ?PortalServer $portal, ?string $linkUrl, ?string $password): array
    {
        return [
            'name' => (string) ($patient->fullname ?: $patient->moid), 'contacts' => BookletSheet::contactsOf($patient), 'cabinet' => $cabinet,
            'base' => $portal !== null ? rtrim(trim((string) $portal->url), '/') : '', 'linkUrl' => $linkUrl, 'password' => $password,
        ];
    }

    /**
     * Данные для письма с буклетом входа: проверки как у печатной страницы.
     *
     * @return array<string,mixed>
     * @throws CabinetActionException нет ни ссылки, ни пароля
     */
    public static function context(Patient $patient): array
    {
        $cabinet = CabinetActions::cabinet($patient);
        $portal = PortalServer::current();
        $key = $cabinet->linkKey();
        $password = $cabinet->tempPassword();
        if ($key === null && $password === null) {
            throw new CabinetActionException(Yii::t('medadmin', 'Нечего отправлять: сначала выдайте пациенту пароль или ссылку для входа.'));
        }
        $linkUrl = $key !== null && $portal !== null ? AccessKey::url((string) $portal->url, $key) : null;

        return self::data($patient, $cabinet, $portal, $linkUrl, $password);
    }

    public static function html(Patient $patient, ?string $language = null): string
    {
        $cabinet = CabinetActions::cabinet($patient);
        $portal = PortalServer::current();
        $key = $cabinet->linkKey();
        $password = $cabinet->tempPassword();
        if ($key === null && $password === null) {
            throw new CabinetActionException(Yii::t('medadmin', 'Нечего печатать: сначала выдайте пациенту пароль или ссылку для входа.'));
        }
        // язык выбирает администратор; не выбрал — язык пациента (при регистрации пациент ещё не менял его на портале, тогда — язык по умолчанию)
        $lang = PortalLang::normalize($language) ?? PortalLang::of($patient->language);
        $linkUrl = $key !== null && $portal !== null ? AccessKey::url((string) $portal->url, $key) : null;
        $logo = Branding::logo();
        $logoSrc = $logo !== null ? 'data:' . $logo['mime'] . ';base64,' . base64_encode((string) file_get_contents($logo['path'])) : null;
        $qrJs = (string) file_get_contents(Yii::getAlias('@frontend/modules/medadmin/assets/js/patient-qr.js'));
        $printed = date('d.m.Y');
        $data = self::data($patient, $cabinet, $portal, $linkUrl, $password);
        PatientEvent::cabinet((int) $patient->id, 'booklet', Tr::src('распечатан буклет с данными для входа'));

        $h = static fn (?string $s): string => Html::encode((string) $s);
        $langs = ['uk-UA' => 'UK', 'ru-RU' => 'RU', 'en-US' => 'EN']; // страница содержит буклет на всех трёх языках; переключение — кнопками рядом с «Печать», без обращения к серверу
        $attach = self::attachments();
        ob_start();
        ?><!doctype html>
<html lang="<?= $h(PortalLang::short($lang)) ?>" translate="no">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $h(PortalLang::t('Личный кабинет пациента', [], $lang)) ?></title>
<style>
<?= self::STYLE ?>
<?= self::ATTACH_STYLE ?>
<?php foreach ($attach as $key => $a): ?>
body:not(.att-<?= $h($key) ?>) .sheet[data-att="<?= $h($key) ?>"] { display: none; }
<?= $a->style() ?>
<?php endforeach; ?></style>
</head>
<body>
<div class="bar">
    <?php foreach ($attach as $key => $a): ?><label class="att"><input type="checkbox" data-att="<?= $h($key) ?>"> <?= $h($a->label()) ?></label><?php endforeach; ?>
    <span class="langs"><?php foreach ($langs as $code => $label): ?><button type="button" data-lang="<?= $h($code) ?>"<?= $code === $lang ? ' class="on"' : '' ?>><?= $h($label) ?></button><?php endforeach; ?></span>
    <button type="button" class="print" onclick="window.print()"><?= $h(Yii::t('medadmin', 'Печать')) ?></button>
</div>
<?php foreach ($langs as $code => $unused): ?>
<?= BookletSheet::page(BookletSheet::cabinet($data, $code), $code, $code !== $lang, $logoSrc, PortalLang::t('Распечатано {date}', ['date' => $printed], $code)) ?>
<?php foreach ($attach as $key => $a): ?><?php foreach ($a->pages($patient, $code) as $page): ?>
<div class="sheet att-sheet" data-lang="<?= $h($code) ?>" data-att="<?= $h($key) ?>"<?= $code !== $lang ? ' hidden' : '' ?>><?= $page ?></div>
<?php endforeach; ?><?php endforeach; ?>
<?php endforeach; ?>
<script><?= $qrJs ?></script>
<script>
<?= self::LANG_JS ?>
<?= self::ATTACH_JS ?>
</script>
</body>
</html>
<?php

        return (string) ob_get_clean();
    }
}
