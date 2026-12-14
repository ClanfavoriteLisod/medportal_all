<?php
// namespace frontend\modules\share\views\layouts

use yii\bootstrap5\BootstrapAsset;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $content */

BootstrapAsset::register($this);
$this->registerCss((string) file_get_contents(__DIR__ . '/../../../patient/views/layouts/portal.css'));
$logo = \common\components\portal\Branding::url();
?>
<?php $this->beginPage() ?>
<!DOCTYPE html>
<html lang="<?= Html::encode(\common\components\i18n\PortalLang::short()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <?php $this->registerCsrfMetaTags() ?>
    <title><?= Html::encode($this->title ?: Yii::t('portal', 'Исследование')) ?> — Lisod</title>
    <?php $this->head() ?>
</head>
<body class="portal">
<?php $this->beginBody() ?>
<div class="portal-wrap">
    <header class="portal-head">
        <span class="portal-brand">
            <?php if ($logo !== null): ?>
                <img src="<?= Html::encode($logo) ?>" alt="Lisod">
            <?php else: ?>
                <span class="brand-mark">LISOD</span><span class="brand-sub"><?= str_replace(' ', '<br>', Html::encode(Yii::t('portal', 'Больница израильской онкологии'))) ?></span>
            <?php endif; ?>
        </span>
        <?= $this->render('@frontend/modules/patient/views/layouts/_lang') ?>
    </header>
    <main class="portal-main">
        <?php foreach (['success', 'danger'] as $type): ?>
            <?php if (Yii::$app->session->hasFlash($type)): ?>
                <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
            <?php endif; ?>
        <?php endforeach; ?>
        <?= $content ?>
    </main>
    <?php if (isset($this->params['fromClinic'])): // кто дал ссылку, известно только на странице исследования; на входе и «недоступна» — без подписи ?>
    <footer class="portal-foot">
        <div><?= $this->params['fromClinic']
            ? Yii::t('portal', 'Исследование подготовлено клиникой для вас и доступно по временной ссылке. Не передавайте ссылку посторонним.')
            : Yii::t('portal', 'Материалы предоставлены пациентом по временной ссылке. Они предназначены только для врача, которому их передали.') ?></div>
    </footer>
    <?php endif; ?>
</div>
<?php $this->endBody() ?>
</body>
</html>
<?php $this->endPage() ?>
