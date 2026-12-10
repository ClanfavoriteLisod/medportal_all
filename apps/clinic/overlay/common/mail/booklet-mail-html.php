<?php
// namespace common\mail
// Буклет письмом: разметка повторяет печатную страницу буклета (BookletSheet::page) — приветствие, вводная фраза, блоки (в два столбца или один по центру) с QR-кодом, ссылкой,
// логином и паролем. Шапка (логотип и контакты), заголовок, плашка-предупреждение и подпись рисует оболочка layouts/html по $this->params. Модель листа готовит BookletSheet.

use common\components\cabinet\BookletSheet;
use yii\helpers\Html;

/** @var \yii\web\View $this */
/** @var \yii\mail\MessageInterface $message */
/** @var array<string,mixed> $m модель листа (BookletSheet::cabinet / study) */
/** @var array<string,string|null> $qr адрес → PNG с QR-кодом */
/** @var array{url:string,label:string}|null $button кнопка под блоками (письма сотрудникам: «Открыть в портале»), если задана */
$button = $button ?? null;
$font = "font-family:Arial,Helvetica,sans-serif;";
$mono = "font-family:'Courier New',Courier,monospace;";
$center = (bool) $m['single'] && !($m['wide'] ?? false);
$align = $center ? 'center' : 'left';

/** Содержимое блока. */
$content = static function (array $b) use ($message, $qr, $font, $mono, $align): string {
    $h = static fn (?string $s): string => Html::encode((string) $s);
    $o = '';
    if ($b['n'] !== null || $b['title'] !== '') { // номер и заголовок — таблицей: Outlook (Word) не знает inline-block, номер-кружок «слипался» с текстом
        $o .= '<table role="presentation" cellpadding="0" cellspacing="0" border="0"' . ($align === 'center' ? ' align="center"' : '') . '><tr>';
        if ($b['n'] !== null) {
            $o .= '<td width="24" height="24" align="center" valign="middle" bgcolor="#0f9d78" style="width:24px;height:24px;border-radius:12px;background-color:#0f9d78;color:#ffffff;font-size:14px;line-height:24px;font-weight:bold;text-align:center;' . $font . '">' . $h((string) $b['n']) . '</td>'
                . '<td width="8" style="width:8px;font-size:0;line-height:0;">&nbsp;</td>';
        }
        $o .= '<td valign="middle" style="font-size:16px;line-height:24px;font-weight:bold;color:#0b7a5d;text-align:left;' . $font . '">' . $h($b['title']) . '</td></tr></table>'
            . '<div style="height:8px;line-height:8px;font-size:0;">&nbsp;</div>';
    }
    foreach ($b['notes'] as $note) {
        $o .= '<div style="font-size:13px;line-height:19px;color:#55645f;' . $font . '">' . $h($note) . '</div>';
    }
    if ($b['qr'] !== null && ($png = $qr[$b['qr']] ?? null) !== null) {
        try {
            $cid = $message->embedContent($png, ['fileName' => 'qr' . substr(md5($b['qr']), 0, 6) . '.png', 'contentType' => 'image/png']);
            $o .= '<div style="margin:8px 0;line-height:0;text-align:center;"><img src="' . $h($cid) . '" width="174" height="174" alt="QR" style="display:inline-block;border:0;width:174px;height:174px;"></div>';
        } catch (\Throwable) {
            // без картинки остаётся ссылка текстом
        }
    }
    if ($b['url'] !== null) {
        $o .= '<div style="margin-top:6px;font-size:11px;line-height:15px;color:#33423d;word-break:break-all;' . $mono . '">' . $h($b['url']) . '</div>';
    }
    foreach ($b['rows'] as [$label, $value, $big]) {
        $o .= '<div style="margin-top:10px;font-size:12px;line-height:17px;letter-spacing:.04em;text-transform:uppercase;color:#6a7a74;text-align:left;' . $font . '">' . $h($label) . '</div>';
        $o .= $big // пароль — ячейкой таблицы: у div Outlook не тянет фон и отступы на всю рамку
            ? '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;"><tr><td bgcolor="#eaf7f2" style="padding:6px 10px;font-size:22px;line-height:28px;font-weight:bold;letter-spacing:.06em;color:#1b2a26;background-color:#eaf7f2;border:2px dashed #0f9d78;border-radius:8px;text-align:left;' . $mono . '">' . $h($value) . '</td></tr></table>'
            : '<div style="margin-top:2px;font-size:16px;line-height:24px;color:#1b2a26;word-break:break-all;text-align:left;' . $font . '">' . $h($value) . '</div>';
    }
    if ($b['after'] !== null) {
        $o .= '<div style="margin-top:8px;font-size:13px;line-height:19px;color:#55645f;' . $font . '">' . $h($b['after']) . '</div>';
    }

    return $o;
};
$boxStyle = "padding:14px 16px;border:1.5px solid #cfe3dc;border-radius:12px;text-align:{$align};";
?>
<?php if (($m['hello'] ?? '') !== ''): ?>
    <p style="margin:<?= $m['title'] === null ? '18px' : '0' ?> 0 <?= ($m['lead'] ?? '') === '' ? '14px' : '6px' ?>;font-size:16px;line-height:24px;color:#1b2a26;<?= $font ?>"><?= BookletSheet::hello($m) ?></p>
<?php endif; ?>
<?php if (($m['lead'] ?? '') !== ''): ?>
    <p style="margin:<?= ($m['hello'] ?? '') === '' ? '10px' : '0' ?> 0 16px;font-size:15px;line-height:22px;color:#55645f;<?= $font ?>"><?= Html::encode($m['lead']) ?></p>
<?php endif; ?>
<?php if (($m['hello'] ?? '') === '' && ($m['lead'] ?? '') === ''): ?><div style="height:12px;line-height:12px;font-size:0;">&nbsp;</div><?php endif; ?>
<?php if ($m['boxes'] === []): ?>
<?php elseif ($center): ?>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0"><tr><td align="center">
        <table role="presentation" width="378" cellpadding="0" cellspacing="0" border="0" style="width:378px;max-width:100%;border-collapse:separate;"><tr>
            <td valign="top" style="<?= $boxStyle ?><?= $font ?>"><?= $content($m['boxes'][0]) ?></td>
        </tr></table>
    </td></tr></table>
<?php else: ?>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;"><tr>
        <?php foreach ($m['boxes'] as $i => $b): ?>
            <?php if ($i > 0): ?><td width="14" style="width:14px;min-width:14px;font-size:0;line-height:0;"><div style="width:14px;height:1px;"></div></td><?php endif; ?>
            <td valign="top" width="<?= count($m['boxes']) > 1 ? '50%' : '100%' ?>" style="width:<?= count($m['boxes']) > 1 ? '50%' : '100%' ?>;<?= $boxStyle ?><?= $font ?>"><?= $content($b) ?></td>
        <?php endforeach; ?>
    </tr></table>
<?php endif; ?>
<?php if ($button !== null): ?>
    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:16px 0 0;"><tr><td>
        <!--[if mso]>
        <v:roundrect xmlns:v="urn:schemas-microsoft-com:vml" xmlns:w="urn:schemas-microsoft-com:office:word" href="<?= Html::encode($button['url']) ?>" style="height:44px;v-text-anchor:middle;width:220px;" arcsize="18%" stroke="f" fillcolor="#0f9d78">
            <w:anchorlock/>
            <center style="color:#ffffff;font-family:Arial,Helvetica,sans-serif;font-size:15px;font-weight:bold;"><?= Html::encode($button['label']) ?></center>
        </v:roundrect>
        <![endif]-->
        <!--[if !mso]><!-- -->
        <a href="<?= Html::encode($button['url']) ?>" style="display:inline-block;background-color:#0f9d78;border-radius:8px;padding:13px 28px;font-size:15px;line-height:18px;font-weight:bold;color:#ffffff;text-decoration:none;<?= $font ?>"><?= Html::encode($button['label']) ?></a>
        <!--<![endif]-->
    </td></tr></table>
<?php endif; ?>
