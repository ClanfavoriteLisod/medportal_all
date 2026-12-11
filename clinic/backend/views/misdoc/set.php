<?php
// namespace backend\views\misdoc

use common\models\MisdocRule;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\MisdocTemplateSet $model */
/** @var array $groups шаблоны по видам МИС */
/** @var MisdocRule[] $rules правила, где выбран набор */
/** @var common\models\Branch[] $branches */

$this->title = $model->isNewRecord ? 'Новый набор шаблонов' : 'Набор шаблонов «' . $model->name . '»';
$this->params['breadcrumbs'][] = ['label' => 'Документы из МИС', 'url' => ['index', 'tab' => 'sets']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="misdoc-set">
    <h1 class="h3"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small">
        Набор — общий список шаблонов для правил автозабора и публикации: выберите его в правилах, и правка набора сразу изменит их все.
        Новые шаблоны МИС сами в набор не попадают («новый» — появился в МИС после последней правки набора).
    </p>
    <?php if ($rules !== []): ?>
        <div class="alert alert-info small py-2">Выбран в правилах:
            <?= implode(', ', array_map(static fn (MisdocRule $r) => ($r->purpose === MisdocRule::TAKE ? 'автозабор' : 'публикация') . ' ' . Html::a(Html::encode($r->title !== '' ? '«' . $r->title . '»' : '№ ' . $r->id), ['rule', 'id' => $r->id]), $rules)) ?>
        </div>
    <?php endif; ?>
    <?php $form = ActiveForm::begin(); ?>
    <div class="row g-3">
        <div class="col-md-6"><?= $form->field($model, 'name')->textInput(['maxlength' => 255]) ?></div>
        <div class="col-md-4"><?= $form->field($model, 'branch_id')->dropDownList(\yii\helpers\ArrayHelper::map($branches, 'id', 'name'), ['disabled' => $rules !== []])
            ->hint($rules !== [] ? 'Набор выбран в правилах этой МИС — подразделение не меняется.' : 'Шаблоны у каждой МИС свои: при смене форма перезагрузится.') ?></div>
        <div class="col-12"></div>
        <div class="col-lg-9">
            <?= $this->render('_tpl-picker', ['groups' => $groups, 'selected' => $model->templateList, 'name' => 'MisdocTemplateSet[templateList][]',
                'newHint' => 'появился в МИС после последней правки набора']) ?>
        </div>
    </div>
    <div class="mt-3">
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
        <?= Html::a('Назад', ['index', 'branch' => $model->branch_id, 'tab' => 'sets'], ['class' => 'btn btn-outline-secondary']) ?>
    </div>
    <?php ActiveForm::end(); ?>
    <script>
    document.getElementById('<?= Html::getInputId($model, 'branch_id') ?>').addEventListener('change', function () {
        location.href = <?= json_encode(\yii\helpers\Url::to(['set', 'id' => $model->isNewRecord ? null : $model->id])) ?> + (<?= $model->isNewRecord ? 'true' : 'false' ?> ? '?' : '&') + 'branch=' + encodeURIComponent(this.value);
    });
    </script>
</div>
