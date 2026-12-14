<?php
// namespace backend\views\branding

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array|null $logo */
/** @var string|null $url */

$this->title = 'Оформление портала';
?>
<div class="branding-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Логотип в шапке кабинета пациента</h2>
        <?php if ($url !== null): ?>
            <div class="p-3 mb-3 border rounded bg-white"><img src="<?= Html::encode($url) ?>" alt="Логотип" style="height:64px;width:auto"></div>
        <?php else: ?>
            <p class="text-muted">Логотип не загружен — в шапке показывается название «LISOD» текстом.</p>
        <?php endif; ?>
        <?= Html::beginForm(['upload'], 'post', ['enctype' => 'multipart/form-data', 'class' => 'row g-2 align-items-end']) ?>
        <div class="col-md-6"><?= Html::fileInput('logo', null, ['class' => 'form-control', 'accept' => 'image/png,image/jpeg,image/webp', 'required' => true]) ?></div>
        <div class="col-auto"><?= Html::submitButton('Загрузить', ['class' => 'btn btn-primary']) ?></div>
        <?= Html::endForm() ?>
        <div class="form-text">PNG, JPEG или WebP до 150 КБ, сторона до 3000 px. Лучше PNG с прозрачным фоном; в шапке высота 64 px, ширина подстраивается. SVG не принимается.</div>
        <?php if ($logo !== null): ?>
            <?= Html::beginForm(['delete'], 'post', ['class' => 'mt-3']) ?><?= Html::submitButton('Удалить логотип', ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => 'Удалить логотип?']) ?><?= Html::endForm() ?>
        <?php endif; ?>
    </div></div>
    <p class="text-muted small">Логотип и все параметры портала задаются здесь, в клинике, и передаются порталу автоматически; на самом портале они только показываются. Телефоны клиники (в шапке мелко, под номером администратора) — Настройки системы → раздел «portal».</p>
</div>
