<?php
// namespace common\mail\layouts
// HTML-оболочка всех писем клиники — в том же виде, что печатный буклет: белая карточка на светлом фоне, логотип слева и телефоны клиники справа,
// зелёная линия, крупный заголовок, содержимое, жёлтая плашка-предупреждение (необязательно), строка с датой и подпись.
// Письмо должно одинаково выглядеть и в Outlook (движок Word: не знает border-radius, max-width, отступов у ссылок, шрифта с body), и в веб-почте:
// таблицы с атрибутами width, шрифт задан на каждой ячейке, кнопка — VML-прямоугольник со скруглением для Outlook и обычная ссылка для остальных.
// Логотип — тот же, что в шапке портала (Оформление портала в клинике), вкладывается в письмо (cid), а не тянется по ссылке: внешние картинки почта блокирует.
// Параметры из $this->params: mailTitle (заголовок), mailFooter (подпись; пустая строка — без подписи), mailWarn (плашка), mailContacts (список [подпись, значение]; по умолчанию — телефоны клиники).

use common\components\i18n\PortalLang;
use common\components\portal\Branding;
use yii\helpers\Html;

/** @var \yii\web\View $this */
/** @var \yii\mail\MessageInterface $message */
/** @var string $content */
$title = (string) ($this->params['mailTitle'] ?? $message->getSubject());
$footer = (string) ($this->params['mailFooter'] ?? PortalLang::t('Это автоматическое сообщение, отвечать на него не нужно. В письме нет медицинских данных: всё доступно только после входа в ваш кабинет на портале.'));
$warn = (string) ($this->params['mailWarn'] ?? '');
$contacts = $this->params['mailContacts'] ?? null;
if ($contacts === null) {
    $phones = array_values(array_filter(array_map('trim', explode(',', (string) \Yii::$app->settings->get('portal.phones')))));
    $contacts = $phones !== [] ? [[PortalLang::t('Телефоны клиники'), implode(', ', $phones)]] : [];
}
$font = "font-family:Arial,Helvetica,sans-serif;";
$logo = Branding::logo();
$cid = null;
if ($logo !== null && in_array($logo['mime'], ['image/png', 'image/jpeg'], true)) { // WebP Outlook не показывает
    $cid = $message->embed($logo['path'], ['fileName' => 'logo.' . ($logo['mime'] === 'image/png' ? 'png' : 'jpg'), 'contentType' => $logo['mime']]);
}
?>
<?php $this->beginPage() ?>
<!doctype html>
<html lang="<?= PortalLang::short() ?>" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta http-equiv="X-UA-Compatible" content="IE=edge">
    <title><?= Html::encode($title) ?></title>
    <!--[if gte mso 9]><xml><o:OfficeDocumentSettings><o:AllowPNG/><o:PixelsPerInch>96</o:PixelsPerInch></o:OfficeDocumentSettings></xml><![endif]-->
    <?php $this->head() ?>
</head>
<body style="margin:0;padding:0;background-color:#eef1f0;<?= $font ?>">
<?php $this->beginBody() ?>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#eef1f0" style="background-color:#eef1f0;"><tr><td align="center" style="padding:24px 12px;<?= $font ?>">
    <table role="presentation" width="720" cellpadding="0" cellspacing="0" border="0" bgcolor="#ffffff" style="width:720px;max-width:100%;background-color:#ffffff;border-radius:14px;border-collapse:separate;">
        <tr><td style="padding:45px 53px 45px;border-radius:14px;<?= $font ?>" bgcolor="#ffffff">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-bottom:3px solid #0f9d78;"><tr>
                <td valign="middle" style="padding:0 0 10px;<?= $font ?>">
                    <?php if ($cid !== null): ?>
                        <img src="<?= Html::encode($cid) ?>" alt="Lisod" height="56" style="display:block;border:0;outline:none;height:56px;width:auto;">
                    <?php else: ?>
                        <span style="font-size:30px;line-height:34px;font-weight:bold;letter-spacing:1.5px;color:#b5835f;<?= $font ?>">LISOD</span>
                    <?php endif; ?>
                </td>
                <td valign="middle" align="right" style="padding:0 0 10px 12px;font-size:14px;line-height:19px;text-align:right;<?= $font ?>">
                    <?php foreach ($contacts as $i => [$label, $value]): ?>
                        <div style="<?= $i > 0 ? 'margin-top:6px;' : '' ?>"><span style="font-size:12px;color:#6a7a74;"><?= Html::encode($label) ?></span><br><strong style="font-size:15px;color:#0b7a5d;"><?= Html::encode($value) ?></strong></div>
                    <?php endforeach; ?>
                </td>
            </tr></table>
            <?php if ($title !== ''): ?>
                <h1 style="margin:18px 0 4px;padding:0;font-size:26px;line-height:32px;font-weight:bold;color:#1b2a26;<?= $font ?>"><?= Html::encode($title) ?></h1>
            <?php endif; ?>
            <?= $content ?>
            <?php if ($warn !== ''): ?>
                <div style="height:16px;line-height:16px;font-size:0;">&nbsp;</div><?php // отступ отдельным блоком: margin у таблицы с фоном Outlook закрашивает внутри ?>
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#fff7e0" style="background-color:#fff7e0;border:1px solid #f0d78a;border-radius:10px;border-collapse:separate;"><tr>
                    <td style="padding:10px 14px;font-size:13px;line-height:19px;color:#1b2a26;<?= $font ?>"><?= Html::encode($warn) ?></td>
                </tr></table>
            <?php endif; ?>
            <?php if ($footer !== ''): ?>
                <p style="margin:16px 0 0;font-size:12px;line-height:18px;color:#8a9a94;<?= $font ?>"><?= Html::encode($footer) ?></p>
            <?php endif; ?>
            <p style="margin:14px 0 0;font-size:12px;line-height:18px;color:#8a9a94;text-align:right;<?= $font ?>"><?= Html::encode(PortalLang::t('Отправлено {date}', ['date' => date('d.m.Y')])) ?></p>
        </td></tr>
    </table>
</td></tr></table>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
