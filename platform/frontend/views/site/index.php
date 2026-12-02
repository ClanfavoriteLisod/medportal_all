<?php
// namespace frontend\views\site

use yii\helpers\Html;

/** @var yii\web\View $this */

$this->title = Yii::t('app', 'Главная');
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="site-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p><?= Yii::t('app', 'Здравствуйте, {name}!', ['name' => Html::encode(Yii::$app->user->identity->displayName)]) ?></p>
    <p class="text-muted"><?= Yii::t('app', 'Это стартовая страница Frontend — разделы проекта добавляются в меню (frontend/config/app-menu.php).') ?></p>
</div>
