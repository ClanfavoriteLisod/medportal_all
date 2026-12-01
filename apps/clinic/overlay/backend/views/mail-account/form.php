<?php
// namespace backend\views\mail-account

use common\components\web\SecretField;
use common\models\MailAccount;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var MailAccount $model */

$this->title = $model->isNewRecord ? 'Новый почтовый ящик' : 'Почтовый ящик: ' . $model->title;
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['/module/index']];
$this->params['breadcrumbs'][] = ['label' => 'Почта', 'url' => ['/module/view', 'id' => 'mail']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="mail-account-form">
    <h1><?= Html::encode($this->title) ?></h1>

    <?php $form = ActiveForm::begin(); ?>
    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-5"><?= $form->field($model, 'title')->textInput(['maxlength' => true, 'placeholder' => 'например Основная почта']) ?></div>
            <div class="col-md-3"><?= $form->field($model, 'code')->textInput(['maxlength' => true, 'readonly' => !$model->isNewRecord, 'placeholder' => 'main'])->hint('Латиницей; после создания не меняется.') ?></div>
            <div class="col-md-4 pt-4"><?= $form->field($model, 'is_default')->checkbox()->hint('Почта всего приложения; ящик по умолчанию — один.') ?></div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Отправитель</h2>
        <div class="row g-3">
            <div class="col-md-6"><?= $form->field($model, 'from_email')->textInput(['maxlength' => true, 'placeholder' => 'noreply@example.com']) ?></div>
            <div class="col-md-6"><?= $form->field($model, 'from_name')->textInput(['maxlength' => true, 'placeholder' => 'например Медпортал']) ?></div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Сервер</h2>
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'transport')->dropDownList(MailAccount::transports(), ['id' => 'mailaccount-transport']) ?></div>
            <div class="col-md-5"><?= $form->field($model, 'host')->textInput(['maxlength' => true, 'placeholder' => 'smtp.example.com']) ?></div>
            <div class="col-md-3"><?= $form->field($model, 'port')->textInput(['type' => 'number', 'min' => 0, 'max' => 65535]) ?></div>
            <div class="col-md-6"><?= $form->field($model, 'encryption')->dropDownList(MailAccount::encryptions()) ?></div>
            <div class="col-md-6 pt-4"><?= $form->field($model, 'verify_cert')->checkbox()->hint('Выключать только для внутреннего сервера с самоподписанным сертификатом.') ?></div>
            <div class="col-md-6"><?= $form->field($model, 'username')->textInput(['maxlength' => true, 'autocomplete' => 'off'])->hint('Пусто — без входа (релей по IP).') ?></div>
            <div class="col-md-6"><?= SecretField::render($this, $form, $model, 'newPassword', 'mail', 'password') ?></div>
        </div>
    </div></div>

    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('Отмена', ['/module/view', 'id' => 'mail'], ['class' => 'btn btn-link']) ?>
    <?php ActiveForm::end(); ?>
</div>
