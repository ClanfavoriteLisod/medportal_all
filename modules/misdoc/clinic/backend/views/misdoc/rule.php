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
$inT = array_flip($model->templateList);
/** @var bool $keepScope */
$nOff = $nNew = 0;
foreach ($groups as $g) {
    foreach ($g['tpls'] as $t) {
        $nOff += $t['off'] ? 1 : 0;
        $nNew += $t['new'] ? 1 : 0;
    }
}
?>
<div class="misdoc-rule">
    <h1 class="h3"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small">
        <?= $take ? 'Документы МИС, подходящие под условия, воркер берёт в карточку пациента (или не берёт — «не брать», чтобы исключить часть из правила ниже).'
            : 'Для документов, взятых автоматически: публиковать пациенту, не публиковать или «как в МИС» — опубликовать, если в шаблоне МИС «Відправляти при затвердженні» и документ затверджений. Неподтверждённые в МИС не публикуются; снятие подтверждения в МИС снимает публикацию.' ?>
        Правило берёт отмеченные шаблоны (галочка вида — отметить или снять все его шаблоны; новые шаблоны МИС сами в правило не попадают — «новый»: появился в МИС после последней правки правила). Статусы и «отправлен» — дополнительные условия. Пустой список — любое значение.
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
        <div class="col-lg-9">
            <div class="d-flex align-items-center gap-2 mb-1">
                <label class="form-label mb-0">Шаблоны</label>
                <span class="small text-muted" id="misdoc-tpl-count"></span>
                <label class="small ms-auto text-nowrap"><input type="checkbox" class="form-check-input me-1" id="misdoc-f-off" checked>скрывать отключённые (<?= $nOff ?>)</label>
                <label class="small ms-2 text-nowrap"><input type="checkbox" class="form-check-input me-1" id="misdoc-f-new"<?= $nNew ? '' : ' disabled' ?>>только новые (<?= $nNew ?>)</label>
                <input type="search" class="form-control form-control-sm ms-2" style="max-width:16rem" placeholder="поиск шаблона" id="misdoc-tpl-q">
            </div>
            <div class="border rounded p-2" style="max-height:32rem;overflow:auto" id="misdoc-tpl">
                <?php if ($groups === []): ?><div class="text-muted small">Шаблонов нет.</div><?php endif; ?>
                <?php foreach ($groups as $k => $g):
                    $k = (string) $k;
                    $open = array_intersect_key($g['tpls'], $inT) !== [];
                    ?>
                    <details class="misdoc-grp" data-k="<?= Html::encode($k) ?>"<?= $open ? ' open' : '' ?>>
                        <summary class="d-flex align-items-center gap-2">
                            <span class="misdoc-arrow" aria-hidden="true">&#9656;</span>
                            <input type="checkbox" class="form-check-input m-0 misdoc-gk" title="отметить / снять все шаблоны вида">
                            <span class="fw-semibold"><?= Html::encode($g['name']) ?></span>
                            <span class="small text-muted misdoc-gc"></span>
                        </summary>
                        <div class="misdoc-tpls" style="columns:2 22rem">
                            <?php foreach ($g['tpls'] as $tid => $t):
                                $tid = (string) $tid;
                                $on = isset($inT[$tid]);
                                ?>
                                <label class="d-block misdoc-t" style="break-inside:avoid" data-q="<?= Html::encode(mb_strtolower($t['name'] . ' ' . $tid)) ?>"<?= $t['off'] ? ' data-off="1"' : '' ?><?= $t['new'] ? ' data-new="1"' : '' ?>>
                                    <input type="checkbox" class="form-check-input me-1" value="<?= Html::encode($tid) ?>"<?= $on ? ' checked' : '' ?>>
                                    <span><?= Html::encode($t['name']) ?></span> <span class="small text-muted">[<?= Html::encode($tid) ?>]</span>
                                    <?= $t['new'] ? '<span class="badge text-bg-success">новый</span>' : '' ?>
                                    <?= $t['off'] ? '<span class="badge text-bg-secondary" title="в МИС стоит «запрет создания»">запрет создания</span>' : '' ?>
                                    <?= !empty($t['gone']) ? '<span class="badge text-bg-danger">нет в МИС</span>' : '' ?>
                                </label>
                            <?php endforeach; ?>
                            <?php if ($g['tpls'] === []): ?><span class="small text-muted">шаблонов нет</span><?php endif; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
            <div id="misdoc-tpl-post"></div>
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
        <?= Html::a('Назад', ['index', 'tab' => 'rules'], ['class' => 'btn btn-outline-secondary']) ?>
    </div>
    <?php ActiveForm::end(); ?>
    <style>
        #misdoc-tpl { padding: 0 !important; }
        .misdoc-grp + .misdoc-grp { border-top: 1px solid var(--bs-border-color, #dee2e6); }
        .misdoc-grp > summary { list-style: none; cursor: pointer; padding: .35rem .6rem; user-select: none; }
        .misdoc-grp > summary::-webkit-details-marker { display: none; }
        .misdoc-grp > summary:hover { background: var(--bs-tertiary-bg, #f8f9fa); }
        .misdoc-grp[open] > summary { background: var(--bs-tertiary-bg, #f8f9fa); border-bottom: 1px solid var(--bs-border-color-translucent, rgba(0,0,0,.08)); }
        .misdoc-arrow { display: inline-block; width: 1rem; text-align: center; color: var(--bs-secondary-color, #6c757d); transition: transform .15s; }
        .misdoc-grp[open] .misdoc-arrow { transform: rotate(90deg); }
        .misdoc-off { display: none !important; }
        .misdoc-tpls { padding: .35rem .6rem .5rem 3.1rem; }
    </style>
    <script>
    (function () {
        var box = document.getElementById('misdoc-tpl'), q = document.getElementById('misdoc-tpl-q');
        if (!box) { return; }
        var grps = box.querySelectorAll('.misdoc-grp');
        var fOff = document.getElementById('misdoc-f-off'), fNew = document.getElementById('misdoc-f-new');
        // апострофы бывают разные (' ’ ʼ) — сравниваем без различия
        var norm = function (t) { return t.toLowerCase().replace(/[\u0027\u2019\u02BC\u0060\u00B4]/g, "'").replace(/\s+/g, ' ').trim(); };
        box.querySelectorAll('.misdoc-t').forEach(function (l) { l.dataset.q = norm(l.dataset.q); });
        grps.forEach(function (g) { g.dataset.open0 = g.open ? '1' : ''; });
        var lastNarrow = false;
        // видимость: поиск, «только новые», «скрывать отключённые» (отмеченный отключённый виден всегда)
        function filter() {
            var s = q ? norm(q.value) : '', onlyNew = fNew && fNew.checked, hideOff = fOff && fOff.checked, narrow = !!s || onlyNew;
            grps.forEach(function (g) {
                var any = false;
                g.querySelectorAll('.misdoc-t').forEach(function (l) {
                    var c = l.querySelector('input');
                    var ok = (!s || l.dataset.q.indexOf(s) >= 0) && (!onlyNew || l.dataset.new === '1') && (!hideOff || l.dataset.off !== '1' || c.checked);
                    l.classList.toggle('misdoc-off', !ok); // не hidden: у label d-block (display: block !important)
                    any = any || ok;
                });
                g.classList.toggle('misdoc-off', !any && (narrow || (hideOff && g.querySelector('.misdoc-t') !== null)));
                if (narrow) { g.open = any; } else if (lastNarrow) { g.open = g.dataset.open0 === '1'; } // фильтр снят — группы как были
            });
            lastNarrow = narrow;
            apply();
        }
        function apply() {
            var total = 0;
            grps.forEach(function (g) {
                var gk = g.querySelector('.misdoc-gk'), n = 0, m = 0, vn = 0, vm = 0;
                g.querySelectorAll('.misdoc-t').forEach(function (l) {
                    var c = l.querySelector('input');
                    if (c.checked) { n++; }
                    if (l.dataset.off !== '1' || c.checked) { m++; }
                    if (!l.classList.contains('misdoc-off')) { vm++; if (c.checked) { vn++; } }
                });
                // галочка вида — по видимым шаблонам
                gk.checked = vm > 0 && vn === vm;
                gk.indeterminate = vn > 0 && vn < vm;
                gk.disabled = vm === 0;
                g.querySelector('.misdoc-gc').textContent = n + ' из ' + m;
                total += n;
            });
            document.getElementById('misdoc-tpl-count').textContent = total ? '(отмечено: ' + total + ')' : '';
        }
        box.addEventListener('click', function (e) {
            if (e.target.classList.contains('misdoc-gk')) { e.stopPropagation(); } // галочка вида не сворачивает группу
        });
        box.addEventListener('change', function (e) {
            if (e.target.classList.contains('misdoc-gk')) { // отметить/снять все видимые шаблоны вида (с учётом поиска и фильтров)
                e.target.closest('.misdoc-grp').querySelectorAll('.misdoc-t:not(.misdoc-off) input').forEach(function (c) { c.checked = e.target.checked; });
            }
            apply();
        });
        if (q) { q.addEventListener('input', filter); }
        if (fOff) { fOff.addEventListener('change', filter); }
        if (fNew) { fNew.addEventListener('change', filter); }
        box.addEventListener('toggle', function (e) {
            if (!lastNarrow && e.target.classList && e.target.classList.contains('misdoc-grp')) { e.target.dataset.open0 = e.target.open ? '1' : ''; }
        }, true);
        // при сохранении — только отмеченные шаблоны
        box.closest('form').addEventListener('submit', function () {
            var out = document.getElementById('misdoc-tpl-post'), add = function (f, v) {
                var i = document.createElement('input'); i.type = 'hidden'; i.name = 'MisdocRule[' + f + '][]'; i.value = v; out.appendChild(i);
            };
            out.innerHTML = '';
            box.querySelectorAll('.misdoc-t input:checked').forEach(function (c) { add('templateList', c.value); });
        });
        filter();
    })();
    </script>
</div>
