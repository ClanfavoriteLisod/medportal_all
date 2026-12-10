<?php
// namespace backend\views\misdoc

use common\models\MisdocRule;
use yii\bootstrap5\ActiveForm;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var MisdocRule $model */
/** @var array $statuses */
/** @var common\models\Branch[] $branches */

$take = $model->purpose === MisdocRule::TAKE;
$this->title = ($model->isNewRecord ? 'Новое правило ' : 'Правило ') . ($take ? 'автозабора' : 'публикации');
$this->params['breadcrumbs'][] = ['label' => 'Документы из МИС', 'url' => ['index', 'tab' => 'rules']];
$this->params['breadcrumbs'][] = $this->title;
/** @var array{templates: string[], kinds: string[], folders: string[]} $legacy старые условия правила (до наборов) */
/** @var common\models\MisdocTemplateSet[] $sets */
?>
<div class="misdoc-rule">
    <h1 class="h3"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small">
        <?= $take ? 'Документы МИС, подходящие под условия, воркер берёт в карточку пациента (или не берёт — «не брать», чтобы исключить часть из правила ниже).'
            : 'Для документов, взятых автоматически: публиковать пациенту, не публиковать или «как в МИС» — опубликовать, если в шаблоне МИС «Відправляти при затвердженні» и документ затверджений. Неподтверждённые в МИС не публикуются; снятие подтверждения в МИС снимает публикацию.' ?>
        Шаблоны правила — выбранные наборы (вкладка «Наборы шаблонов»: общий список для правил автозабора и публикации своей МИС). Статусы и «отправлен» — дополнительные условия. Ничего не выбрано — любое значение.
    </p>
    <?php $form = ActiveForm::begin(); ?>
    <div class="row g-3">
        <div class="col-md-5"><?= $form->field($model, 'title')->textInput(['maxlength' => 255]) ?></div>
        <div class="col-md-3"><?= $form->field($model, 'branch_id')->dropDownList(ArrayHelper::map($branches, 'id', 'name'), $model->branch_id === null ? ['prompt' => '— выберите —'] : [])
            ->hint('Наборы шаблонов у каждой МИС свои: при смене форма перезагрузится.') ?></div>
        <div class="col-md-2"><?= $form->field($model, 'sort')->input('number') ?></div>
        <div class="col-md-2 pt-4"><?= $form->field($model, 'enabled')->checkbox() ?></div>
        <div class="col-md-6"><?= $form->field($model, 'action')->dropDownList(MisdocRule::actions($model->purpose)) ?></div>
        <?php if ($model->purpose === MisdocRule::PUBLISH): ?>
            <div class="col-md-4"><?= $form->field($model, 'sent')->dropDownList(['' => 'любой', '1' => 'да — отправлен кому угодно', '0' => 'нет'])
                ->hint('Правила проверяются заново при каждом изменении документа в МИС (утверждение, отправка, правка) и только включают публикацию.') ?></div>
        <?php endif; ?>
        <div class="col-12"></div>
        <div class="col-lg-9">
            <label class="form-label">Наборы шаблонов</label>
            <div class="border rounded p-2">
                <?php foreach ($sets as $set): ?>
                    <div class="form-check">
                        <input type="checkbox" class="form-check-input" name="MisdocRule[setList][]" id="set-<?= (int) $set->id ?>" value="<?= (int) $set->id ?>"<?= in_array((string) $set->id, $model->setList, true) ? ' checked' : '' ?>>
                        <label class="form-check-label" for="set-<?= (int) $set->id ?>"><?= Html::encode($set->name) ?></label>
                        <span class="small text-muted">— шаблонов: <?= count($set->templateList) ?></span>
                        <?= Html::a('изменить', ['set', 'id' => $set->id], ['class' => 'small ms-1', 'target' => '_blank']) ?>
                    </div>
                <?php endforeach; ?>
                <?php if ($sets === []): ?><div class="small text-muted">У этой МИС наборов нет.</div><?php endif; ?>
                <?= Html::hiddenInput('MisdocRule[setList][]', '__none') ?>
                <div class="mt-1"><?= Html::a('+ новый набор', ['set', 'branch' => $model->branch_id], ['class' => 'small', 'target' => '_blank']) ?> <span class="small text-muted">(откроется в новой вкладке; после сохранения обновите эту страницу)</span></div>
            </div>
            <?php if ($legacy['templates'] !== [] || $legacy['kinds'] !== [] || $legacy['folders'] !== []): ?>
                <div class="alert alert-warning small mt-2 mb-0">
                    У правила остались прежние условия (<?= implode(', ', array_filter([
                        $legacy['templates'] !== [] ? 'шаблоны: ' . count($legacy['templates']) : '',
                        $legacy['kinds'] !== [] ? 'виды: ' . Html::encode(implode(', ', $legacy['kinds'])) : '',
                        $legacy['folders'] !== [] ? 'папки: ' . Html::encode(implode(', ', $legacy['folders'])) : '',
                    ])) ?>) — они работают, пока правило не сохранено; при сохранении останутся только наборы.
                </div>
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
    // смена МИС — наборы другие: перечитать форму
    document.getElementById('<?= Html::getInputId($model, 'branch_id') ?>').addEventListener('change', function () {
        location.href = <?= json_encode(\yii\helpers\Url::to(['rule', 'id' => $model->isNewRecord ? null : $model->id, 'purpose' => $model->purpose])) ?> + '&branch=' + encodeURIComponent(this.value);
    });
    </script>
</div>
