<?php
// namespace backend\views\storage

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $active index | assignments */
?>
<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><?= Html::a('Хранилища', ['index'], ['class' => 'nav-link' . ($active === 'index' ? ' active' : '')]) ?></li>
    <li class="nav-item"><?= Html::a('Назначения', ['assignments'], ['class' => 'nav-link' . ($active === 'assignments' ? ' active' : '')]) ?></li>
</ul>
<?php foreach (['success', 'danger'] as $type): ?>
    <?php if (Yii::$app->session->hasFlash($type)): ?>
        <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
    <?php endif; ?>
<?php endforeach; ?>
