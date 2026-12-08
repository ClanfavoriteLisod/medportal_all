<?php
// namespace backend\views\misdoc

use common\models\MisdocRule;
use yii\bootstrap5\ActiveForm;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var MisdocRule $model */
/** @var array<string, array{name: string, tpls: array<string, array{name: string, off: bool}>}> $groups шаблоны по видам МИС */
/** @var array $statuses */
/** @var common\models\Branch[] $branches */

$take = $model->purpose === MisdocRule::TAKE;
$this->title = ($model->isNewRecord ? 'Новое правило ' : 'Правило ') . ($take ? 'автозабора' : 'публикации');
$this->params['breadcrumbs'][] = ['label' => 'Документы из МИС', 'url' => ['index', 'tab' => 'rules']];
$this->params['breadcrumbs'][] = $this->title;
/** @var bool $keepScope */
/** @var common\models\MisdocTemplateSet[] $sets */
?>
<div class="misdoc-rule">
    <h1 class="h3"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small">
        <?= $take ? 'Документы МИС, подходящие под условия, воркер берёт в карточку пациента (или не берёт — «не брать», чтобы исключить часть из правила ниже).'
            : 'Для документов, взятых автоматически: публиковать пациенту, не публиковать или «как в МИС» — опубликовать, если в шаблоне МИС «Відправляти при затвердженні» и документ затверджений. Неподтверждённые в МИС не публикуются; снятие подтверждения в МИС снимает публикацию.' ?>
        Правило берёт шаблоны выбранных наборов и отмеченные шаблоны (набор — общий список для нескольких правил, вкладка «Наборы шаблонов»; галочка вида — отметить или снять все его шаблоны; новые шаблоны МИС сами в правило не попадают). Статусы и «отправлен» — дополнительные условия. Пустой список — любое значение.
    </p>
    <?php $form = ActiveForm::begin(); ?>
    <div class="row g-3">
        <div class="col-md-5"><?= $form->field($model, 'title')->textInput(['maxlength' => 255]) ?></div>
        <div class="col-md-3"><?= $form->field($model, 'branch_id')->dropDownList(ArrayHelper::map($branches, 'id', 'name'), $model->branch_id === null ? ['prompt' => '— выберите —'] : [])
            ->hint('Шаблоны и наборы у каждой МИС свои: при смене форма перезагрузится.') ?></div>
        <div class="col-md-2"><?= $form->field($model, 'sort')->input('number') ?></div>
        <div class="col-md-2 pt-4"><?= $form->field($model, 'enabled')->checkbox() ?></div>
        <div class="col-md-6"><?= $form->field($model, 'action')->dropDownList(MisdocRule::actions($model->purpose)) ?></div>
        <?php if ($model->purpose === MisdocRule::PUBLISH): ?>
            <div class="col-md-4"><?= $form->field($model, 'sent')->dropDownList(['' => 'любой', '1' => 'да — отправлен кому угодно', '0' => 'нет'])
                ->hint('Правила проверяются заново при каждом изменении документа в МИС (утверждение, отправка, правка) и только включают публикацию.') ?></div>
        <?php endif; ?>
        <div class="col-12"></div>
        <div class="col-lg-9">
            <?= $this->render('_tpl-picker', ['groups' => $groups, 'selected' => $model->templateList, 'name' => 'MisdocRule[templateList][]',
                'sets' => $sets, 'selectedSets' => $model->setList, 'setName' => 'MisdocRule[setList][]', 'newHint' => 'появился в МИС после последней правки правила']) ?>
            <?php if ($keepScope): ?>
                <?= Html::hiddenInput('keepScope', 1) ?>
                <?php foreach (['kindList' => $model->kindList, 'folderList' => $model->folderList] as $f => $list): foreach ($list as $v): ?>
                    <?= Html::hiddenInput('MisdocRule[' . $f . '][]', $v) ?>
                <?php endforeach; endforeach; ?>
                <div class="small text-warning mt-1">МИС недоступна: виды и папки правила сохранятся как были.</div>
            <?php endif; ?>
        </div>
        <div class="col-lg-3">
            <label class="form-label">Статусы утверждения</label>
            <div class="border rounded p-2"><?= Html::activeCheckboxList($model, 'statusList', $statuses, ['unselect' => '__none', 'separator' => '<br>']) ?></div>
        </div>
    </div>
    <div class="mt-3">
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
        <?= Html::a('Назад', ['index', 'branch' => $model->branch_id, 'tab' => 'rules'], ['class' => 'btn btn-outline-secondary']) ?>
    </div>
    <?php ActiveForm::end(); ?>
    <script>
    // смена МИС — шаблоны и наборы другие: перечитать форму
    document.getElementById('<?= Html::getInputId($model, 'branch_id') ?>').addEventListener('change', function () {
        location.href = <?= json_encode(\yii\helpers\Url::to(['rule', 'id' => $model->isNewRecord ? null : $model->id, 'purpose' => $model->purpose])) ?> + '&branch=' + encodeURIComponent(this.value);
    });
    </script>
</div>
