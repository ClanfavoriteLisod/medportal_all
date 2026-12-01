<?php
// namespace frontend\views\layouts

use yii\bootstrap5\BootstrapAsset;
use yii\bootstrap5\BootstrapPluginAsset;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $content */

// Минимальный layout для страницы входа: без шапки и меню, только Bootstrap.
BootstrapAsset::register($this);
BootstrapPluginAsset::register($this);

$this->beginPage();
?>
<!DOCTYPE html>
<html lang="<?= Yii::$app->language ?>">
<head>
    <meta charset="<?= Yii::$app->charset ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?= Html::csrfMetaTags() ?>
    <title><?= Html::encode($this->title ? $this->title . ' — ' . Yii::$app->name : Yii::$app->name) ?></title>
    <?php $this->head() ?>
</head>
<body>
<?php $this->beginBody() ?>

<?php foreach (['success', 'error', 'warning', 'info'] as $flashType): ?>
    <?php if (Yii::$app->session->hasFlash($flashType)): ?>
        <div class="alert alert-<?= $flashType === 'error' ? 'danger' : $flashType ?> position-fixed top-0 start-50 translate-middle-x mt-3" style="z-index: 2000;">
            <?= Html::encode(Yii::$app->session->getFlash($flashType)) ?>
        </div>
    <?php endif; ?>
<?php endforeach; ?>

<?= $content ?>

<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
