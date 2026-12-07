<?php
// namespace backend\views\workplace

use common\models\AccessGroup;
use common\models\Workplace;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var Workplace $w */
/** @var AccessGroup[] $groups */
/** @var string[] $granted группы (роли) с правом workplace.<код> */
/** @var array{sections: array<string,string[]>, blocks: array<string,string[]>}|null $preview что видно на месте: подпись => группы */
/** @var array<string,array> $schema настройки модулей для рабочего места (Workplace::optionSchema) */

$this->title = $w->isNewRecord ? 'Новое рабочее место' : $w->title;
$this->params['breadcrumbs'][] = ['label' => 'Рабочие места', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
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
    </div></div></div>

    <div class="row g-3">
        <div class="col-md-4"><div class="card h-100"><div class="card-body">
            <h2 class="h6">Группы с доступом</h2>
            <div class="form-text mb-2">Получают право <code>workplace.<?= Html::encode($w->code ?: 'код') ?></code>. Что им видно и можно — права в «<?= Html::a('Группах доступа', ['/access-group/index']) ?>».</div>
            <?php foreach ($groups as $g): ?>
                <label class="form-check"><?= Html::checkbox('groups[]', in_array($g->name, $granted, true), ['value' => $g->name, 'class' => 'form-check-input']) ?> <?= Html::encode($g->title) ?> <code class="small"><?= Html::encode($g->name) ?></code></label>
            <?php endforeach; ?>
        </div></div></div>
        <?php foreach ($preview === null ? [] : ['sections' => 'Разделы меню', 'blocks' => 'Вкладки карточки пациента'] as $part => $title): ?>
        <div class="col-md-4"><div class="card h-100"><div class="card-body">
            <h2 class="h6"><?= $title ?></h2>
            <div class="form-text mb-2">По правам групп места (меняются в «Группах доступа»).</div>
            <?php foreach ($preview[$part] as $label => $who): ?>
                <div class="<?= $who === [] ? 'text-muted' : '' ?>"><?= $who === [] ? '—' : '✓' ?> <?= Html::encode($label) ?><?php if ($who !== [] && count($who) < count($granted)): ?> <span class="small text-muted">(<?= Html::encode(implode(', ', $who)) ?>)</span><?php endif; ?></div>
            <?php endforeach; ?>
        </div></div></div>
        <?php endforeach; ?>
    </div>
    <?php
    // настройки модулей — только тех, чьи права есть у групп места; у новых мест — после первого сохранения
    $byModule = [];
    foreach ($schema as $key => $def) {
        if (!$w->isNewRecord && $w->usesModule($def['module'])) {
            $byModule[$def['module']][$key] = $def;
        }
    }
    // списки модулей для этого места (модуль «Списки»)
    $slotsBy = [];
    if (!$w->isNewRecord && \common\components\lists\Lists::enabled()) {
        foreach (\common\components\lists\Lists::slots(null, 'workplace') as $slot => $def) {
            if ($w->usesModule($def['module'])) {
                $slotsBy[$def['module']][$slot] = $def;
                $byModule[$def['module']] ??= [];
            }
        }
    }
    ?>
    <?php foreach ($byModule as $moduleId => $defs): ?>
        <div class="card mt-3"><div class="card-body">
            <h2 class="h6">Настройки модуля «<?= Html::encode(\common\modules\ModuleRegistry::get($moduleId)?->title() ?? $moduleId) ?>» для этого места</h2>
            <div class="row g-3">
            <?php foreach ($defs as $key => $def): $val = $w->option($key); $name = 'options[' . $key . ']'; ?>
                <div class="<?= in_array($def['type'] ?? '', ['text', 'groups'], true) ? 'col-12' : 'col-md-6' ?>">
                    <label class="form-label"><?= Html::encode($def['label'] ?? $key) ?></label>
                    <?php if (($def['type'] ?? '') === 'bool'): ?>
                        <?= Html::dropDownList($name, $val ? '1' : '0', ['1' => 'да', '0' => 'нет'], ['class' => 'form-select']) ?>
                    <?php elseif (($def['type'] ?? '') === 'enum'): ?>
                        <?= Html::dropDownList($name, (string) $val, (array) $def['options'], ['class' => 'form-select']) ?>
                    <?php elseif (($def['type'] ?? '') === 'groups'): ?>
                        <?= Html::hiddenInput($name . '[]', '') /* ничего не отмечено — пустой список, а не «не прислано» */ ?>
                        <div class="border rounded p-2" style="max-height:12rem;overflow:auto">
                            <?php foreach ($groups as $g): ?>
                                <label class="form-check"><?= Html::checkbox($name . '[]', in_array($g->name, (array) $val, true), ['value' => $g->name, 'class' => 'form-check-input']) ?> <?= Html::encode($g->title) ?> <code class="small"><?= Html::encode($g->name) ?></code></label>
                            <?php endforeach; ?>
                        </div>
                    <?php elseif (($def['type'] ?? '') === 'text'): ?>
                        <?= Html::textarea($name, (string) $val, ['class' => 'form-control', 'rows' => 3]) ?>
                    <?php else: ?>
                        <?= Html::textInput($name, (string) $val, ['class' => 'form-control']) ?>
                    <?php endif; ?>
                    <?php if (!empty($def['help'])): ?><div class="form-text"><?= Html::encode($def['help']) ?></div><?php endif; ?>
                </div>
            <?php endforeach; ?>
            </div>
            <?php if (!empty($slotsBy[$moduleId])): ?>
                <h3 class="h6 mt-3 mb-1">Списки</h3>
                <div class="form-text mb-2">Свой список для этого места; не выбран — список модуля по умолчанию (страница модуля). Списки — «Система → Списки».</div>
                <?= $this->render('@backend/views/lists/_slots', ['slots' => $slotsBy[$moduleId], 'scope' => $w->listScope()]) ?>
            <?php endif; ?>
        </div></div>
    <?php endforeach; ?>
    <?= Html::submitButton($w->isNewRecord ? 'Создать' : 'Сохранить', ['class' => 'btn btn-primary my-3']) ?>
    <?= Html::endForm() ?>
</div>
