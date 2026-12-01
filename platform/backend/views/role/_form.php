<?php
// namespace backend\views\role

use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var backend\models\AuthItemForm $model */
/** @var array $permissionOptions */
?>
<div class="role-form">

    <?php $form = ActiveForm::begin(); ?>

    <?= $form->field($model, 'name')->textInput([
        'maxlength' => true,
        'readonly' => $model->isProtected(),
    ])->hint($model->isProtected() ? 'Встроенная роль — имя менять нельзя (на него ссылается код).' : 'Латиницей, например: accountant.') ?>

    <?= $form->field($model, 'description')->textInput(['maxlength' => true]) ?>

    <?= $form->field($model, 'children')->checkboxList($permissionOptions)
        ->hint('Роль получает все отмеченные права. Новые права заводятся в разделе «Права».') ?>

    <div class="mt-4">
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-success']) ?>
    </div>

    <?php ActiveForm::end(); ?>

</div>
