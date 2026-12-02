<?php
// namespace backend\views\role

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var backend\models\AuthItemForm $model */
/** @var array $permissionOptions */

$this->title = 'Изменить роль: ' . $model->name;
$this->params['breadcrumbs'][] = ['label' => 'Роли', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="role-update">
    <h1><?= Html::encode($this->title) ?></h1>
    <?= $this->render('_form', ['model' => $model, 'permissionOptions' => $permissionOptions]) ?>
</div>
