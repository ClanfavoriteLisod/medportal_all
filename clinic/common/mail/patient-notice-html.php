<?php
// namespace common\mail
// Письмо пациенту «на портале есть новое»: абзацы текста и кнопка со ссылкой на портал (если задана). Оболочка — layouts/html.php.
// Кнопка: в Outlook — VML-прямоугольник со скруглением (у обычной ссылки он теряет отступы и скругление), в остальных клиентах — ссылка со стилем.

use common\components\i18n\PortalLang;
use yii\helpers\Html;

/** @var \yii\web\View $this */
/** @var string[] $paragraphs абзацы текста (без ссылки) */
/** @var string|null $url адрес портала */
$font = "font-family:Arial,Helvetica,sans-serif;";
?>
<?php foreach ($paragraphs as $p): ?>
    <p style="margin:0 0 16px;font-size:16px;line-height:24px;color:#1b2a26;<?= $font ?>"><?= nl2br(Html::encode($p), false) ?></p>
<?php endforeach; ?>
<?php if ($url !== null): ?>
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:8px 0 18px;"><tr><td>
        <!--[if mso]>
        <v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="<?= Html::encode($url) ?>" style="height:44px;v-text-anchor:middle;width:200px;" arcsize="18%" stroke="f" fillcolor="#0f9d78">
            <w:anchorlock/>
            <center style="color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;"><?= Html::encode(PortalLang::t('Открыть портал')) ?></center>
        </v:roundrect>
        <![endif]-->
        <!--[if !mso]><!-- -->
        <a href="<?= Html::encode($url) ?>" style="display:inline-block;background-color:#0f9d78;border-radius:8px;padding:13px 28px;font-size:15px;line-height:18px;font-weight:bold;color:#ffffff;text-decoration:none;<?= $font ?>"><?= Html::encode(PortalLang::t('Открыть портал')) ?></a>
        <!--<![endif]-->
    </td></tr></table>
    <p style="margin:0 0 6px;font-size:13px;line-height:19px;color:#777777;<?= $font ?>"><?= Html::encode(PortalLang::t('Если кнопка не открывается, скопируйте ссылку в браузер:')) ?><br><a href="<?= Html::encode($url) ?>" style="color:#0b7a5d;word-break:break-all;"><?= Html::encode($url) ?></a></p>
<?php endif; ?>
