<?php
// namespace backend\views\workplace

use common\models\AccessGroup;
use common\models\Workplace;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var Workplace $w */
/** @var AccessGroup[] $groups */
/** @var string[] $granted группы (роли) с правом workplace.<код> */
/** @var array<string,array{label:string,route:string,module:string}> $sections разделы меню модулей */
/** @var array<string,string> $blocks вкладки карточки пациента: ключ => подпись */

$this->title = $w->isNewRecord ? 'Новое рабочее место' : $w->title;
$this->params['breadcrumbs'][] = ['label' => 'Рабочие места', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$selSections = $w->sectionKeys();
$selBlocks = $w->blockKeys();
?>
<div class="workplace-form">
    <div class="d-flex justify-content-between align-items-center mb-2">
        <h1 class="mb-0"><?= Html::encode($this->title) ?><?= $w->isNewRecord ? '' : ' <code class="fs-6">/' . Html::encode($w->code) . '</code>' ?></h1>
        <?php if (!$w->isNewRecord): ?>
            <div class="d-flex gap-2">
                <?= Html::a('Открыть рабочее место', '/' . $w->code, ['class' => 'btn btn-outline-secondary', 'target' => '_blank']) ?>
                <?= Html::beginForm(['delete', 'id' => $w->id], 'post') ?>
                <?= Html::submitButton('Удалить', ['class' => 'btn btn-outline-danger', 'data-confirm' => 'Удалить рабочее место и снять право ' . $w->permission() . ' со всех групп?']) ?>
                <?= Html::endForm() ?>
            </div>
        <?php endif; ?>
    </div>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($w->hasErrors()): ?>
        <div class="alert alert-danger"><?= Html::encode(implode(' ', $w->getErrorSummary(true))) ?></div>
    <?php endif; ?>

    <?= Html::beginForm('', 'post') ?>
    <div class="card mb-3"><div class="card-body"><div class="row g-3">
        <div class="col-md-3">
            <label class="form-label">Код (адрес)</label>
            <?= Html::textInput('Workplace[code]', $w->code, ['class' => 'form-control', 'required' => true, 'disabled' => !$w->isNewRecord, 'placeholder' => 'endoscopy']) ?>
            <div class="form-text">Адрес <code>/код</code> и право <code>workplace.код</code>; после создания не меняется.</div>
        </div>
        <div class="col-md-5">
            <label class="form-label">Название</label>
            <?= Html::textInput('Workplace[title]', $w->title, ['class' => 'form-control', 'required' => true, 'placeholder' => 'Ендоскопія']) ?>
        </div>
        <div class="col-md-4 d-flex align-items-end">
            <label class="form-check"><?= Html::hiddenInput('Workplace[enabled]', 0) ?><?= Html::checkbox('Workplace[enabled]', (bool) $w->enabled, ['class' => 'form-check-input', 'value' => 1]) ?> Включено</label>
        </div>
        <div class="col-md-6">
            <label class="form-label">Область данных</label>
            <?= Html::dropDownList('Workplace[scope]', $w->scope, Workplace::SCOPES, ['class' => 'form-select']) ?>
            <div class="form-text">«Только данные этого рабочего места» — записи видео и очереди отделения; пациентов ищут по всей клинике.</div>
        </div>
        <div class="col-md-6">
            <label class="form-label">Публикация видео</label>
            <?= Html::dropDownList('Workplace[publish_policy]', $w->publish_policy, Workplace::POLICIES, ['class' => 'form-select']) ?>
        </div>
        <div class="col-12">
            <label class="form-label">Частые названия процедур (по одному в строке)</label>
            <?= Html::textarea('Workplace[title_presets]', (string) $w->title_presets, ['class' => 'form-control', 'rows' => 3, 'placeholder' => "Гастроскопія\nКолоноскопія"]) ?>
        </div>
    </div></div></div>

    <div class="row g-3">
        <div class="col-md-4"><div class="card h-100"><div class="card-body">
            <h2 class="h6">Группы с доступом</h2>
            <div class="form-text mb-2">Получают право <code>workplace.<?= Html::encode($w->code ?: 'код') ?></code>. Права внутри — в «Группах доступа».</div>
            <?php foreach ($groups as $g): ?>
                <label class="form-check"><?= Html::checkbox('groups[]', in_array($g->name, $granted, true), ['value' => $g->name, 'class' => 'form-check-input']) ?> <?= Html::encode($g->title) ?> <code class="small"><?= Html::encode($g->name) ?></code></label>
            <?php endforeach; ?>
        </div></div></div>
        <div class="col-md-4"><div class="card h-100"><div class="card-body">
            <h2 class="h6">Разделы меню</h2>
            <div class="form-text mb-2">Все отмечены — все разделы (новые появятся сами).</div>
            <?php foreach ($sections as $key => $s): ?>
                <label class="form-check"><?= Html::checkbox('sections[]', $selSections === null || in_array($key, $selSections, true), ['value' => $key, 'class' => 'form-check-input']) ?> <?= Html::encode($s['label']) ?></label>
            <?php endforeach; ?>
        </div></div></div>
        <div class="col-md-4"><div class="card h-100"><div class="card-body">
            <h2 class="h6">Вкладки карточки пациента</h2>
            <div class="form-text mb-2">Видны, только если у сотрудника есть право на вкладку.</div>
            <?php foreach ($blocks as $key => $label): ?>
                <label class="form-check"><?= Html::checkbox('blocks[]', $selBlocks === null || in_array($key, $selBlocks, true), ['value' => $key, 'class' => 'form-check-input']) ?> <?= Html::encode($label) ?></label>
            <?php endforeach; ?>
        </div></div></div>
    </div>
    <?= Html::submitButton($w->isNewRecord ? 'Создать' : 'Сохранить', ['class' => 'btn btn-primary my-3']) ?>
    <?= Html::endForm() ?>
</div>
