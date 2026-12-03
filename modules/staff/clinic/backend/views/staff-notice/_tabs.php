<?php
// namespace backend\views\staff-notice

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $active index | settings */
/** @var int $unread непрочитанных у вошедшего */
?>
<ul class="nav nav-tabs mb-3">
    <li class="nav-item"><?= Html::a('Уведомления' . ($unread > 0 ? ' <span class="badge text-bg-light">' . (int) $unread . '</span>' : ''), ['index'], ['class' => 'nav-link' . ($active === 'index' ? ' active' : '')]) ?></li>
    <li class="nav-item"><?= Html::a('Настройки', ['settings'], ['class' => 'nav-link' . ($active === 'settings' ? ' active' : '')]) ?></li>
</ul>
