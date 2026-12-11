<?php
// namespace common\mail\layouts
// Текстовая оболочка писем пациентам (для почтовых клиентов без HTML).

/** @var \yii\web\View $this */
/** @var \yii\mail\MessageInterface $message */
/** @var string $content */
$this->beginPage();
$this->beginBody();
?>
<?= $content ?>

--
<?= \common\components\i18n\PortalLang::t('Это автоматическое сообщение, отвечать на него не нужно.') ?>
<?php $this->endBody(); $this->endPage() ?>
