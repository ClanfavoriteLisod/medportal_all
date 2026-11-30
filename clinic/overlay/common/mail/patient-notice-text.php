<?php
// namespace common\mail
// Текстовая версия письма пациенту «на портале есть новое».

/** @var \yii\web\View $this */
/** @var string[] $paragraphs */
/** @var string|null $url */
?>
<?= implode("\n\n", $paragraphs) ?>
<?= $url !== null ? "\n\n" . $url : '' ?>
