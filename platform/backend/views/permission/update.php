<?php
// namespace backend\views\permission

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var backend\models\AuthItemForm $model */

$this->title = 'Изменить право: ' . $model->name;
$this->params['breadcrumbs'][] = ['label' => 'Права', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="permission-update">
    <h1><?= Html::encode($this->title) ?></h1>
    <?= $this->render('_form', ['model' => $model]) ?>
</div>
