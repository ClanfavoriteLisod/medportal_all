<?php
// namespace backend\views\branch

use common\components\mis\MisTypes;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;
use common\components\web\SecretField;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var common\models\Branch $model */

$this->title = $model->isNewRecord ? 'Новое подразделение' : 'Подразделение: ' . $model->name;
$this->params['breadcrumbs'][] = ['label' => 'Подразделения', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;

$hints = [];
foreach (MisTypes::all() as $code => $type) {
    $hints[$code] = ['dsn' => $type['dsnHint'], 'charset' => $type['charset']];
}
?>
<div class="branch-form">
    <h1><?= Html::encode($this->title) ?></h1>

    <?php $form = ActiveForm::begin(); ?>
    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Подразделение</h2>
        <div class="row g-3">
            <div class="col-md-6"><?= $form->field($model, 'name')->textInput(['maxlength' => true]) ?></div>
            <div class="col-md-3"><?= $form->field($model, 'moid_prefix')->textInput(['maxlength' => true, 'placeholder' => 'например BK'])->hint('Приставка MOID пациентов этого подразделения. В МИС номер хранится уже с ней (BK65432); здесь она нужна, чтобы узнавать филиал по MOID. У главной обычно пусто.') ?></div>
            <div class="col-md-3 pt-4">
                <?= $form->field($model, 'is_main')->checkbox()->hint('Приоритет профиля пациента; главная — одна.') ?>
                <?= $form->field($model, 'active')->checkbox() ?>
            </div>
        </div>
        <div class="row g-3">
            <div class="col-md-6"><?= $form->field($model, 'archive_of')->dropDownList(
                \yii\helpers\ArrayHelper::map(\common\models\Branch::find()->where(['archive_of' => null])->andFilterWhere(['<>', 'id', $model->id])->orderBy('id')->all(), 'id', 'name'),
                ['prompt' => '— нет, это рабочее подразделение —']
            )->hint('Только для старой МИС подразделения (например, прежняя ARIA главной клиники). Её карточки привязываются к нашим пациентам по MOID, новые пациенты не создаются, профиль не меняется; в списках подразделений её нет. Импорт — кнопкой «Связать с архивом», воркер её не читает (spec/MIS-ARCHIVE.md).') ?></div>
        </div>
    </div></div>

    <div class="card mb-3"><div class="card-body">
        <h2 class="h6">Подключение к МИС (только чтение)</h2>
        <div class="row g-3">
            <div class="col-md-4"><?= $form->field($model, 'mis_type')->dropDownList(MisTypes::labels(), ['id' => 'branch-mis_type']) ?></div>
            <div class="col-md-8"><?= $form->field($model, 'mis_dsn')->textInput(['maxlength' => true, 'id' => 'branch-mis_dsn'])->hint('<span id="dsn-hint"></span>') ?></div>
            <div class="col-md-4"><?= $form->field($model, 'mis_username')->textInput(['maxlength' => true, 'autocomplete' => 'off']) ?></div>
            <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newPassword', 'branch', 'mis_password') ?></div>
            <div class="col-md-4"><?= $form->field($model, 'mis_charset')->dropDownList(MisTypes::charsets(), ['id' => 'branch-mis_charset']) ?></div>
            <div class="col-md-4"><?= $form->field($model, 'moid_external_suffix')->textInput(['maxlength' => true, 'placeholder' => 'например -P'])->hint('Хвост Patient ID в PACS для исследований, сделанных не в клинике (принесены пациентом): MOID + суффикс, 12345-P. Обычно задан только у главной клиники; у филиалов пусто.') ?></div>
            <div class="col-md-12"><?= $form->field($model, 'import_enabled')->checkbox()->hint('Воркер mis-import читает карточки этого подразделения.') ?></div>
        </div>
    </div></div>

    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?= Html::a('Отмена', ['index'], ['class' => 'btn btn-link']) ?>
    <?php ActiveForm::end(); ?>
</div>
<?php
ViewScript::js($this, '@backend/assets/js/branch-form.js', ['hints' => $hints, 'isNew' => $model->isNewRecord]);
