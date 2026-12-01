<?php
// namespace backend\views\user

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var backend\models\UserForm $model */
/** @var array $roleOptions */

$this->title = 'Изменить: ' . $model->username;
$this->params['breadcrumbs'][] = ['label' => 'Пользователи', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="user-update">
    <h1><?= Html::encode($this->title) ?></h1>
    <?= $this->render('_form', ['model' => $model, 'roleOptions' => $roleOptions]) ?>
</div>
