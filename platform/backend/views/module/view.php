<?php
// namespace backend\views\module

use common\modules\AppModule;
use common\modules\ModuleRegistry;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var AppModule $module */
/** @var bool $enabled */
/** @var array $groups настройки модуля по группам */
/** @var string[] $dependents включённые модули, которые от него зависят */
/** @var string[] $missing выключенные модули, без которых он не работает */
/** @var string|null $extra свой блок модуля (вид _<id>) */

$this->title = $module->title();
$this->params['breadcrumbs'][] = ['label' => 'Модули', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
?>
<div class="module-view">

    <div class="d-flex justify-content-between align-items-center mb-2">
        <h1 class="mb-0">
            <?= Html::encode($this->title) ?>
            <?= $enabled ? '<span class="badge text-bg-success fs-6 align-middle">включён</span>' : '<span class="badge text-bg-secondary fs-6 align-middle">выключен</span>' ?>
        </h1>
        <?php if ($module->canDisable()): ?>
            <?= Html::beginForm(['toggle', 'id' => $module->id()], 'post') ?>
            <?= Html::hiddenInput('enabled', $enabled ? '0' : '1') . Html::hiddenInput('back', 'view') ?>
            <?= Html::submitButton($enabled ? 'Выключить' : 'Включить', [
                'class' => 'btn ' . ($enabled ? 'btn-outline-danger' : 'btn-outline-success'),
                'data-confirm' => $enabled ? 'Выключить модуль? Он пропадёт у всех пользователей.' : null,
            ]) ?>
            <?= Html::endForm() ?>
        <?php endif; ?>
    </div>
    <p class="text-muted"><?= Html::encode($module->description()) ?></p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if (!$enabled): ?>
        <div class="alert alert-secondary">Модуль выключен: его права не действуют, воркеры простаивают. Настройки можно менять заранее.</div>
    <?php endif; ?>
    <?php if ($missing !== []): ?>
        <div class="alert alert-warning">Не работает без выключенных модулей: <?= Html::encode(ModuleRegistry::titles($missing)) ?>.</div>
    <?php endif; ?>

    <dl class="row small mb-3">
        <dt class="col-sm-2">Код</dt><dd class="col-sm-10"><code><?= Html::encode($module->id()) ?></code></dd>
        <dt class="col-sm-2">Зависит от</dt><dd class="col-sm-10"><?= $module->requires() !== [] ? Html::encode(ModuleRegistry::titles($module->requires())) : '—' ?></dd>
        <dt class="col-sm-2">От него зависят</dt><dd class="col-sm-10"><?= $dependents !== [] ? Html::encode(ModuleRegistry::titles($dependents)) : '—' ?></dd>
        <dt class="col-sm-2">Воркеры</dt><dd class="col-sm-10"><?= $module->workers() !== [] ? Html::encode(implode(', ', $module->workers())) : '—' ?></dd>
        <dt class="col-sm-2">Таблицы</dt><dd class="col-sm-10"><?= $module->tables() !== [] ? Html::encode(implode(', ', $module->tables())) : '—' ?></dd>
        <?php if ($module->permissions() !== []): ?>
            <dt class="col-sm-2">Права</dt><dd class="col-sm-10"><?= Html::encode(implode(', ', array_keys($module->permissions()))) ?></dd>
        <?php endif; ?>
    </dl>

    <?= $extra !== null ? $this->render($extra, ['module' => $module, 'enabled' => $enabled]) : '' ?>

    <?php $listSlots = \common\components\lists\Lists::enabled() ? \common\components\lists\Lists::slots($module->id()) : []; ?>
    <?php if ($listSlots !== []): ?>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6">Списки</h2>
            <p class="small text-muted">Списки модуля по умолчанию. У рабочего места можно выбрать свой — в его карточке («Рабочие места»).</p>
            <?= $this->render('/lists/_slots', ['slots' => $listSlots, 'scope' => '', 'form' => true]) ?>
        </div></div>
    <?php endif; ?>

    <?php if ($groups !== []): ?>
        <h2 class="h5">Настройки</h2>
        <?= $this->render('/setting/_groups', ['groups' => $groups, 'module' => $module->id()]) ?>
    <?php else: ?>
        <p class="text-muted">Своих настроек у модуля нет.</p>
    <?php endif; ?>
</div>
