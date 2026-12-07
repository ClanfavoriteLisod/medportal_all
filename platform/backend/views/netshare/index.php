<?php
// namespace backend\views\netshare

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var bool $enabled модуль «Сетевые диски» включён */

$this->title = 'Сетевые диски';
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="netshare-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?><div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$enabled): ?>
        <div class="alert alert-warning">Модуль «Сетевые диски» выключен (<?= Html::a('Модули', ['/module/view', 'id' => 'netshare']) ?>): диски не подключаются.</div>
    <?php endif; ?>
    <?= $this->render('@backend/views/module/_netshare', ['module' => null, 'enabled' => $enabled]) ?>
    <p class="small text-muted"><?= Html::a('Модуль «Сетевые диски»', ['/module/view', 'id' => 'netshare']) ?> — включение и выключение.</p>
</div>
