<?php
// namespace common\mail
// Инструкция для пациента письмом: страницы инструкции подряд (HTML из Markdown, GuideMail), в конце — блок «Если что-то не получается» в рамке.
// Шапку (логотип и контакты), заголовок и подпись рисует оболочка layouts/html. Почтовые программы не читают <style>: стили — у каждого тега.

/** @var \yii\web\View $this */
/** @var string[] $pages HTML страниц */
/** @var string $help HTML блока помощи (может быть пустым) */
$font = 'font-family:Arial,Helvetica,sans-serif;';
$styles = [
    'h1' => 'margin:16px 0 6px;font-size:20px;line-height:26px;color:#0b7a5d;',
    'h2' => 'margin:18px 0 6px;font-size:18px;line-height:24px;color:#0b7a5d;',
    'h3' => 'margin:14px 0 4px;font-size:15px;line-height:21px;color:#1b2a26;',
    'p' => 'margin:0 0 8px;font-size:14px;line-height:21px;color:#1b2a26;',
    'ol' => 'margin:0 0 8px;padding-left:22px;',
    'ul' => 'margin:0 0 8px;padding-left:22px;',
    'li' => 'margin:0 0 3px;font-size:14px;line-height:21px;color:#1b2a26;',
    'em' => 'font-style:normal;color:#55645f;',
    'a' => 'color:#0b7a5d;',
    'td' => 'border:1px solid #cfe3dc;padding:3px 6px;font-size:13px;',
    'th' => 'border:1px solid #cfe3dc;padding:3px 6px;font-size:13px;',
];
$inline = static function (string $html) use ($styles, $font): string {
    return (string) preg_replace_callback('/<(' . implode('|', array_keys($styles)) . ')(\s[^>]*)?>/i', static function (array $m) use ($styles, $font): string {
        return '<' . $m[1] . ($m[2] ?? '') . ' style="' . $styles[strtolower($m[1])] . $font . '">';
    }, $html);
};
?>
<div style="height:8px;line-height:8px;font-size:0;">&nbsp;</div>
<?php foreach ($pages as $page): ?>
    <?= $inline($page) ?>
<?php endforeach; ?>
<?php if ($help !== ''): ?>
    <div style="height:14px;line-height:14px;font-size:0;">&nbsp;</div>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="border-collapse:separate;"><tr>
        <td style="padding:10px 14px;border:1.5px solid #0f9d78;border-radius:12px;<?= $font ?>"><?= $inline((string) preg_replace('#<h[1-4]>(.*?)</h[1-4]>#s', '<p><strong>$1</strong></p>', $help)) ?></td>
    </tr></table>
<?php endif; ?>
