<?php
// namespace backend\views\module

use common\modules\AppModule;
use common\modules\ModuleRegistry;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<string,AppModule> $modules */
/** @var array<string,int> $settingsCount модуль => число настроек */

$this->title = 'Модули';
$this->params['breadcrumbs'][] = $this->title;

$sections = [
    AppModule::KIND_FUNCTION => 'Функции',
    AppModule::KIND_INTEGRATION => 'Интеграции',
];
?>
<div class="module-index">

    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        Выключенный модуль пропадает у всех пользователей (его права не действуют), его воркеры простаивают. Данные не удаляются:
        после включения всё на месте. Модуль нельзя выключить, пока от него зависят включённые.
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php foreach ($sections as $kind => $sectionTitle): ?>
        <div class="card mb-3">
            <div class="card-header fw-semibold"><?= Html::encode($sectionTitle) ?></div>
            <div class="card-body p-0">
                <table class="table table-striped table-sm mb-0 align-middle">
                    <thead><tr><th class="ps-3">Модуль</th><th>Зависит от</th><th>Воркеры</th><th>Настройки</th><th class="pe-3"></th></tr></thead>
                    <tbody>
                    <?php foreach ($modules as $id => $m): if ($m->kind() !== $kind) { continue; } $on = ModuleRegistry::isEnabled($id); ?>
                        <tr<?= $on ? '' : ' class="text-muted"' ?>>
                            <td class="ps-3">
                                <?= Html::a(Html::encode($m->title()), ['view', 'id' => $id]) ?>
                                <code class="small"><?= Html::encode($id) ?></code>
                                <?= $on ? '' : '<span class="badge text-bg-secondary">выключен</span>' ?>
                                <?= $m->portal() ? '<span class="badge text-bg-light" title="Есть часть на портале пациента">портал</span>' : '' ?>
                                <div class="small text-muted"><?= Html::encode($m->description()) ?></div>
                            </td>
                            <td class="small"><?= $m->requires() !== [] ? Html::encode(ModuleRegistry::titles($m->requires())) : '—' ?></td>
                            <td class="small"><?= $m->workers() !== [] ? Html::encode(implode(', ', $m->workers())) : '—' ?></td>
                            <td><?= (int) ($settingsCount[$id] ?? 0) ?: '—' ?></td>
                            <td class="pe-3 text-nowrap text-end">
                                <?php if (!$m->canDisable()): ?>
                                    <span class="small text-muted">всегда включён</span>
                                <?php else: ?>
                                    <?= Html::beginForm(['toggle', 'id' => $id], 'post', ['class' => 'd-inline']) ?>
                                    <?= Html::hiddenInput('enabled', $on ? '0' : '1') ?>
                                    <?= Html::submitButton($on ? 'Выключить' : 'Включить', [
                                        'class' => 'btn btn-sm ' . ($on ? 'btn-outline-danger' : 'btn-outline-success'),
                                        'data-confirm' => $on ? 'Выключить модуль «' . $m->title() . '»? Он пропадёт у всех пользователей.' : null,
                                    ]) ?>
                                    <?= Html::endForm() ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endforeach; ?>
</div>
