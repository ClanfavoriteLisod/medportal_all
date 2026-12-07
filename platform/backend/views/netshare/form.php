<?php
// namespace backend\views\netshare

use common\components\web\SecretField;
use common\models\NetShare;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var NetShare $model */

$this->title = $model->isNewRecord ? 'Новый сетевой диск' : 'Сетевой диск: ' . $model->title;
$this->params['breadcrumbs'][] = ['label' => 'Сетевые диски', 'url' => ['/netshare/index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="netshare-form">
    <h1><?= Html::encode($this->title) ?></h1>

    <?php $form = ActiveForm::begin(); ?>
    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-5"><?= $form->field($model, 'title')->textInput(['maxlength' => true, 'placeholder' => 'например Ендоскопія, каб. 205']) ?></div>
            <div class="col-md-3"><?= $form->field($model, 'code')->textInput(['maxlength' => true, 'readonly' => !$model->isNewRecord, 'placeholder' => 'video205'])
                ->hint('Латиницей; после создания не меняется. Путь на сервере: <code>' . Html::encode(NetShare::base()) . '/&lt;код&gt;</code>') ?></div>
            <div class="col-md-4 pt-4"><?= $form->field($model, 'enabled')->checkbox()->hint('Выключенный диск служба отключает от сервера.') ?></div>
            <div class="col-md-8"><?= $form->field($model, 'share')->textInput(['maxlength' => true, 'placeholder' => '\\\\192.168.5.100\\205'])
                ->hint('Как в проводнике Windows: <code>\\\\сервер\\папка</code> (или <code>//сервер/папка</code>). Сервер — IP или полное имя (<code>fs2.lisod.local</code>): короткое имя, которое Windows находит сама, сервер Linux может не найти.') ?></div>
            <div class="col-md-4"><?= $form->field($model, 'mode')->dropDownList(NetShare::modes())
                ->hint('Для записей видео — только чтение: исходники на файловом сервере не меняются.') ?></div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Вход на файловый сервер</h2>
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'username')->textInput(['maxlength' => true, 'autocomplete' => 'off'])->hint('Пусто — гостевой вход. Можно <code>ДОМЕН\\логин</code>.') ?></div>
            <div class="col-md-3"><?= $form->field($model, 'domain')->textInput(['maxlength' => true, 'placeholder' => 'LISOD'])->hint('Учётка домена — домен; локальная учётка файлового сервера — пусто.') ?></div>
            <div class="col-md-5"><?= SecretField::render($this, $form, $model, 'newPassword', 'netshare', 'password', [],
                    !$model->isNewRecord && (string) $model->password !== '' ? null : 'Хранится зашифрованным; на сервере — в файле, доступном только root.') ?></div>
            <div class="col-md-4"><?= $form->field($model, 'smb_version')->dropDownList(NetShare::versions())->hint('Менять, только если сервер не подключается автоматически.') ?></div>
        </div>
    </div></div>

    <?= Html::submitButton('Сохранить и подключить', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('Отмена', ['/netshare/index'], ['class' => 'btn btn-link']) ?>
    <?php ActiveForm::end(); ?>
</div>
