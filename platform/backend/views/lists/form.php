<?php
// namespace backend\views\lists

use common\components\lists\Lists;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\ListDef $model */
/** @var array<string,array> $kinds */
/** @var array<string,string> $languages язык => подпись */
/** @var array<int,string> $options объекты вида (не для строк): id => подпись */
/** @var common\models\ListItem[] $items */
/** @var string $slot из какого слота создаётся (сразу выбрать в нём) */
/** @var string $scope */
/** @var string $back куда вернуться */
/** @var list<array{slot:string,scope:string}> $usage */

$this->title = $model->isNewRecord ? 'Новый список: ' . mb_strtolower($model->kindLabel()) : 'Список: ' . $model->title;
$this->params['breadcrumbs'][] = ['label' => 'Списки', 'url' => ['index']];
$this->params['breadcrumbs'][] = $this->title;
$checked = array_flip(array_filter(array_map(static fn ($i) => $i->ref_id, $items), static fn ($v) => $v !== null));
$slots = Lists::slots();
?>
<div class="lists-form">
    <h1><?= Html::encode($this->title) ?></h1>
    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?><div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div><?php endif; ?>
    <?php endforeach; ?>
    <?php if ($slot !== ''): ?>
        <div class="alert alert-info small">После сохранения список будет выбран в «<?= Html::encode($slots[$slot]['label'] ?? $slot) ?>» (<?= Html::encode(Lists::scopeLabel($scope)) ?>).</div>
    <?php endif; ?>

    <?= Html::beginForm('', 'post', ['id' => 'list-form']) ?>
    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-5">
                <?= Html::activeLabel($model, 'title', ['class' => 'form-label']) ?>
                <?= Html::activeTextInput($model, 'title', ['class' => 'form-control' . ($model->hasErrors('title') ? ' is-invalid' : ''), 'maxlength' => 128, 'placeholder' => 'Врачи эндоскопии']) ?>
                <?= Html::error($model, 'title', ['class' => 'invalid-feedback']) ?>
            </div>
            <div class="col-md-4">
                <?= Html::activeLabel($model, 'code', ['class' => 'form-label']) ?>
                <?= Html::activeTextInput($model, 'code', ['class' => 'form-control' . ($model->hasErrors('code') ? ' is-invalid' : ''), 'maxlength' => 64, 'placeholder' => 'из названия']) ?>
                <?= Html::error($model, 'code', ['class' => 'invalid-feedback']) ?>
                <div class="form-text">Латиницей; пусто — составится из названия. Для журнала и поиска, можно менять.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label">Что в списке</label>
                <div class="form-control-plaintext"><?= Html::encode($model->kindLabel()) ?></div>
            </div>
        </div>
        <?php if ($usage !== []): ?>
            <div class="small text-muted mt-2">Выбран: <?= Html::encode(implode('; ', array_map(static fn ($u) => '«' . ($slots[$u['slot']]['label'] ?? $u['slot']) . '» — ' . Lists::scopeLabel($u['scope']), $usage))) ?></div>
        <?php endif; ?>
    </div></div>

    <?php if ($model->hasErrors('kind')): ?>
        <div class="alert alert-danger"><?= implode('<br>', array_map([Html::class, 'encode'], $model->getErrors('kind'))) ?></div>
    <?php endif; ?>
    <?php if ($model->isTexts()): ?>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6"><?= $model->hasCodes() ? 'Значения' : 'Строки' ?></h2>
            <p class="small text-muted">
                <?php if ($model->hasCodes()): ?>
                    <b>Код</b> хранится в данных (например, тип у документа) — у существующих значений его не меняйте: записи с прежним кодом останутся с ним.
                    Убранное значение больше нельзя выбрать, у старых записей показывается прежняя подпись или код.
                <?php endif; ?>
                Пользователь видит подпись на своём языке; нет перевода — на русском, затем любой заполненный.
            </p>
            <table class="table table-sm align-middle mb-2" id="list-texts">
                <thead><tr><th style="width:4.5rem"></th><?php if ($model->hasCodes()): ?><th style="width:11rem">Код</th><?php endif; ?><?php foreach ($languages as $code => $label): ?><th><?= Html::encode($label) ?></th><?php endforeach; ?><th></th></tr></thead>
                <tbody>
                <?php foreach (array_merge($items, [null]) as $n => $it): $t = $it?->texts() ?? []; ?>
                    <tr<?= $it === null ? ' data-template hidden' : '' ?>>
                        <td class="text-nowrap"><button type="button" class="btn btn-link btn-sm p-0" data-act="up" title="Выше">↑</button> <button type="button" class="btn btn-link btn-sm p-0" data-act="down" title="Ниже">↓</button></td>
                        <?php if ($model->hasCodes()): ?><td><input type="text" class="form-control form-control-sm font-monospace" data-code value="<?= Html::encode((string) ($it?->code ?? '')) ?>" maxlength="32" placeholder="code"></td><?php endif; ?>
                        <?php foreach ($languages as $code => $label): ?>
                            <td><input type="text" class="form-control form-control-sm" data-lang="<?= Html::encode($code) ?>" value="<?= Html::encode($t[$code] ?? '') ?>" maxlength="255"></td>
                        <?php endforeach; ?>
                        <td><button type="button" class="btn btn-link btn-sm text-danger p-0" data-act="del">убрать</button></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <button type="button" class="btn btn-outline-secondary btn-sm" data-act="add">Добавить строку</button>
        </div></div>
    <?php else: ?>
        <div class="card mb-3"><div class="card-body">
            <div class="d-flex gap-2 align-items-center mb-2">
                <h2 class="h6 mb-0"><?= Html::encode($model->kindLabel()) ?></h2>
                <input type="search" class="form-control form-control-sm ms-auto" id="list-filter" placeholder="поиск" style="max-width:16rem">
                <label class="small text-nowrap"><input type="checkbox" class="form-check-input" id="list-only"> только отмеченные</label>
                <span class="small text-muted text-nowrap">отмечено: <b id="list-count"><?= count($checked) ?></b></span>
            </div>
            <?php if ($options === []): ?>
                <p class="text-muted mb-0">Выбирать не из чего.</p>
            <?php else: ?>
                <div class="border rounded p-2" style="max-height:28rem;overflow:auto" id="list-refs">
                    <?php foreach ($options as $id => $label): ?>
                        <label class="form-check d-block" data-text="<?= Html::encode(mb_strtolower($label)) ?>"><?= Html::checkbox('refs[]', isset($checked[$id]), ['value' => $id, 'class' => 'form-check-input']) ?> <?= Html::encode($label) ?></label>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div></div>
    <?php endif; ?>

    <div class="d-flex gap-2">
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
        <?= Html::a('Отмена', $back !== '' && str_starts_with($back, '/') && !str_starts_with($back, '//') ? $back : ['index'], ['class' => 'btn btn-link']) ?>
    </div>
    <?= Html::endForm() ?>
    <?php if (!$model->isNewRecord): ?>
        <?= Html::beginForm(['delete', 'id' => $model->id], 'post', ['class' => 'mt-3']) ?>
        <?= Html::submitButton('Удалить список', ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => 'Удалить список «' . $model->title . '»?']) ?>
        <?= Html::endForm() ?>
    <?php endif; ?>
</div>
<?php
$this->registerJs(<<<'JS'
(function () {
    var form = document.getElementById('list-form');
    var table = document.getElementById('list-texts');
    if (table) {
        var body = table.tBodies[0], tpl = body.querySelector('[data-template]');
        form.addEventListener('click', function (e) {
            var act = e.target.getAttribute('data-act'), row = e.target.closest('tr');
            if (act === 'add') { var r = tpl.cloneNode(true); r.removeAttribute('hidden'); r.removeAttribute('data-template'); body.insertBefore(r, tpl); r.querySelector('input').focus(); }
            if (act === 'del') { row.remove(); }
            if (act === 'up' && row.previousElementSibling) { body.insertBefore(row, row.previousElementSibling); }
            if (act === 'down' && row.nextElementSibling && !row.nextElementSibling.hasAttribute('data-template')) { body.insertBefore(row.nextElementSibling, row); }
        });
        // имена полей — по порядку строк при отправке: texts[N][язык]
        form.addEventListener('submit', function () {
            var n = 0;
            body.querySelectorAll('tr:not([data-template])').forEach(function (row) {
                row.querySelectorAll('input[data-lang]').forEach(function (i) { i.name = 'texts[' + n + '][' + i.getAttribute('data-lang') + ']'; });
                var c = row.querySelector('input[data-code]');
                if (c) { c.name = 'codes[' + n + ']'; }
                n++;
            });
        });
    }
    var box = document.getElementById('list-refs');
    if (box) {
        var filter = document.getElementById('list-filter'), only = document.getElementById('list-only'), count = document.getElementById('list-count');
        var apply = function () {
            var q = filter.value.trim().toLowerCase();
            box.querySelectorAll('[data-text]').forEach(function (l) {
                var cb = l.querySelector('input');
                l.hidden = (q !== '' && l.getAttribute('data-text').indexOf(q) < 0) || (only.checked && !cb.checked);
            });
            count.textContent = box.querySelectorAll('input:checked').length;
        };
        filter.addEventListener('input', apply);
        only.addEventListener('change', apply);
        box.addEventListener('change', apply);
    }
})();
JS);
