<?php
// namespace backend\views\lists

use common\components\lists\Lists;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\ListDef[] $lists */
/** @var string $kind фильтр по виду */
/** @var bool $enabled модуль «Списки» включён */

$this->title = 'Списки';
$this->params['breadcrumbs'][] = $this->title;
$kinds = Lists::kinds();
$slots = Lists::slots();
?>
<div class="lists-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?><div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if (!$enabled): ?>
        <div class="alert alert-warning">Модуль «Списки» выключен (<?= Html::a('Модули', ['/module/view', 'id' => 'lists']) ?>): модули работают без списков, как раньше.</div>
    <?php endif; ?>
    <p class="small text-muted">
        Списки для модулей: врачи, частые названия процедур и т. п. Какой список где используется, выбирается в слоте модуля —
        в карточке рабочего места (своё для места) или на странице модуля (по умолчанию). Один список можно выбрать в нескольких местах.
    </p>
    <div class="d-flex flex-wrap gap-2 mb-3 align-items-center">
        <span class="small text-muted">Новый список:</span>
        <?php foreach ($kinds as $k => $def): ?>
            <?= Html::a(Html::encode($def['label']), ['create', 'kind' => $k], ['class' => 'btn btn-sm btn-outline-primary']) ?>
        <?php endforeach; ?>
        <span class="ms-auto small">Показать:
            <?= Html::a('все', ['index'], ['class' => $kind === '' ? 'fw-bold' : '']) ?>
            <?php foreach ($kinds as $k => $def): ?> · <?= Html::a(Html::encode(mb_strtolower($def['label'])), ['index', 'kind' => $k], ['class' => $kind === $k ? 'fw-bold' : '']) ?><?php endforeach; ?>
        </span>
    </div>
    <?php if ($lists === []): ?>
        <p class="text-muted">Списков пока нет.</p>
    <?php else: ?>
        <table class="table table-sm align-middle">
            <thead><tr><th>Название</th><th>Код</th><th>Что в списке</th><th>Элементов</th><th>Где выбран</th></tr></thead>
            <tbody>
            <?php foreach ($lists as $l): ?>
                <tr>
                    <td><?= Html::a(Html::encode($l->title), ['update', 'id' => $l->id]) ?></td>
                    <td><code><?= Html::encode($l->code) ?></code></td>
                    <td class="small"><?= Html::encode($l->kindLabel()) ?></td>
                    <td><?= (int) $l->getItems()->count() ?></td>
                    <td class="small">
                        <?php $use = Lists::usage($l->id); ?>
                        <?= $use === [] ? '<span class="text-muted">нигде</span>' : implode('<br>', array_map(static fn ($u) => Html::encode('«' . ($slots[$u['slot']]['label'] ?? $u['slot']) . '» — ' . Lists::scopeLabel($u['scope'])), $use)) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php endif; ?>
</div>
