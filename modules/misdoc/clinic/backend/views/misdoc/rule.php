<?php
// namespace backend\views\misdoc

use common\models\MisdocRule;
use yii\bootstrap5\ActiveForm;
use yii\helpers\ArrayHelper;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var MisdocRule $model */
/** @var array{templates: array, kinds: array, folders: array, statuses: array} $dicts */
/** @var common\models\Branch[] $branches */

$take = $model->purpose === MisdocRule::TAKE;
$this->title = ($model->isNewRecord ? 'Новое правило ' : 'Правило ') . ($take ? 'автозабора' : 'публикации');
$this->params['breadcrumbs'][] = ['label' => 'Документы из МИС', 'url' => ['index', 'tab' => 'rules']];
$this->params['breadcrumbs'][] = $this->title;
$box = static fn (string $attr, array $items) => '<div style="max-height:16rem;overflow:auto" class="border rounded p-2">'
    . Html::activeCheckboxList($model, $attr, $items, ['unselect' => '__none', 'separator' => '<br>']) . '</div>';
?>
<div class="misdoc-rule">
    <h1 class="h3"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small">
        <?= $take ? 'Документы МИС, подходящие под условия, воркер берёт в карточку пациента (или не берёт — «не брать», чтобы исключить часть из правила ниже).'
            : 'Для документов, взятых автоматически: публиковать пациенту, не публиковать или «как в МИС» — опубликовать, если в шаблоне МИС «Відправляти при затвердженні» и документ затверджений. Неподтверждённые в МИС не публикуются; снятие подтверждения в МИС снимает публикацию.' ?>
        Пустой список — любое значение.
    </p>
    <?php $form = ActiveForm::begin(); ?>
    <div class="row g-3">
        <div class="col-md-5"><?= $form->field($model, 'title')->textInput(['maxlength' => 255]) ?></div>
        <div class="col-md-3"><?= $form->field($model, 'branch_id')->dropDownList(ArrayHelper::map($branches, 'id', 'name'), ['prompt' => 'все подразделения']) ?></div>
        <div class="col-md-2"><?= $form->field($model, 'sort')->input('number') ?></div>
        <div class="col-md-2 pt-4"><?= $form->field($model, 'enabled')->checkbox() ?></div>
        <div class="col-md-6"><?= $form->field($model, 'action')->dropDownList(MisdocRule::actions($model->purpose)) ?></div>
        <?php if ($model->purpose === MisdocRule::PUBLISH): ?>
            <div class="col-md-4"><?= $form->field($model, 'sent')->dropDownList(['' => 'любой', '1' => 'да — отправлен кому угодно', '0' => 'нет'])
                ->hint('Правила проверяются заново при каждом изменении документа в МИС (утверждение, отправка, правка) и только включают публикацию.') ?></div>
        <?php endif; ?>
        <div class="col-12"></div>
        <div class="col-md-6"><label class="form-label">Шаблоны</label><?= $box('templateList', $dicts['templates']) ?></div>
        <div class="col-md-3"><label class="form-label">Виды (группы) МИС</label><?= $box('kindList', $dicts['kinds']) ?></div>
        <div class="col-md-3">
            <label class="form-label">Статусы утверждения</label><?= $box('statusList', $dicts['statuses']) ?>
            <label class="form-label mt-2">Папки</label><?= $box('folderList', $dicts['folders']) ?>
        </div>
    </div>
    <div class="mt-3">
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
        <?= Html::a('Назад', ['index', 'tab' => 'rules'], ['class' => 'btn btn-outline-secondary']) ?>
    </div>
    <?php ActiveForm::end(); ?>
</div>
