<?php
// namespace backend\views\permission

use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var backend\models\AuthItemForm $model */
?>
<div class="permission-form">

    <?php $form = ActiveForm::begin(); ?>

    <?= $form->field($model, 'name')->textInput([
        'maxlength' => true,
        'readonly' => $model->isProtected(),
    ])->hint($model->isProtected() ? 'Встроенное право — имя менять нельзя (на него ссылается код).' : 'Латиницей, например: exportReports. Будет действовать, когда на него сошлётся код.') ?>

    <?= $form->field($model, 'description')->textInput(['maxlength' => true]) ?>

    <div class="mt-4">
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-success']) ?>
    </div>

    <?php ActiveForm::end(); ?>

</div>
