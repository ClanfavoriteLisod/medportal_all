<?php
// namespace backend\views\misdoc

use yii\helpers\Html;

/**
 * Выбор шаблонов МИС по видам (форма правила и набора шаблонов): галочка вида — отметить/снять все, поиск, фильтры «скрывать отключённые» и
 * «только новые» (форма набора шаблонов; блок наборов — если переданы $sets). Отмеченное отправляется при сохранении скрытыми полями $name / $setName.
 */

/** @var yii\web\View $this */
/** @var array<string, array{name: string, tpls: array<string, array{name: string, off: bool, new: bool, gone?: bool}>}> $groups */
/** @var string[] $selected */
/** @var string $name имя поля шаблонов (с []) */
/** @var common\models\MisdocTemplateSet[]|null $sets наборы (только в правиле) */
/** @var string[] $selectedSets */
/** @var string $setName */
/** @var string $newHint что значит «новый» */

$sets ??= null;
$selectedSets ??= [];
$setName ??= '';
$inT = array_flip($selected);
$nOff = $nNew = 0;
foreach ($groups as $g) {
    foreach ($g['tpls'] as $t) {
        $nOff += $t['off'] ? 1 : 0;
        $nNew += $t['new'] ? 1 : 0;
    }
}
?>
            <div class="d-flex align-items-center gap-2 mb-1">
                <label class="form-label mb-0">Шаблоны</label>
                <span class="small text-muted" id="misdoc-tpl-count"></span>
                <label class="small ms-auto text-nowrap"><input type="checkbox" class="form-check-input me-1" id="misdoc-f-off" checked>скрывать отключённые (<?= $nOff ?>)</label>
                <label class="small ms-2 text-nowrap"><input type="checkbox" class="form-check-input me-1" id="misdoc-f-new"<?= $nNew ? '' : ' disabled' ?>>только новые (<?= $nNew ?>)</label>
                <input type="search" class="form-control form-control-sm ms-2" style="max-width:16rem" placeholder="поиск шаблона" id="misdoc-tpl-q">
            </div>
            <?php if ($sets !== null): ?>
                <div class="border rounded p-2 mb-2" id="misdoc-sets">
                    <span class="small text-muted me-2">Наборы шаблонов:</span>
                    <?php foreach ($sets as $set): ?>
                        <label class="me-3 text-nowrap"><input type="checkbox" class="form-check-input me-1" value="<?= (int) $set->id ?>"<?= in_array((string) $set->id, $selectedSets, true) ? ' checked' : '' ?>
                            data-name="<?= Html::encode($set->name) ?>" data-tpls="<?= Html::encode(json_encode(array_values($set->templateList))) ?>"><?= Html::encode($set->name) ?> <span class="small text-muted">(<?= count($set->templateList) ?>)</span></label>
                    <?php endforeach; ?>
                    <?php if ($sets === []): ?><span class="small text-muted">нет — <?= Html::a('создать', ['set'], ['target' => '_blank']) ?></span><?php endif; ?>
                    <?= Html::a('наборы…', ['index', 'tab' => 'sets'], ['class' => 'small ms-1', 'target' => '_blank']) ?>
                </div>
            <?php endif; ?>
            <div class="border rounded p-2" style="max-height:32rem;overflow:auto" id="misdoc-tpl" data-name="<?= Html::encode($name) ?>" data-set-name="<?= Html::encode($setName) ?>">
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
                                    <?= $t['new'] ? '<span class="badge text-bg-success" title="' . Html::encode($newHint) . '">новый</span>' : '' ?>
                                    <?= $t['off'] ? '<span class="badge text-bg-secondary" title="в МИС стоит «запрет создания»">запрет создания</span>' : '' ?>
                                    <?= !empty($t['gone']) ? '<span class="badge text-bg-danger">нет в МИС</span>' : '' ?>
                                    <span class="badge text-bg-info misdoc-inset" hidden></span>
                                </label>
                            <?php endforeach; ?>
                            <?php if ($g['tpls'] === []): ?><span class="small text-muted">шаблонов нет</span><?php endif; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
            <div id="misdoc-tpl-post"></div>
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
        var setsBox = document.getElementById('misdoc-sets');
        // шаблоны выбранных наборов: отмечены и недоступны (берутся из набора), своё отмеченное помнится
        function applySets() {
            var by = {};
            if (setsBox) {
                setsBox.querySelectorAll('input:checked').forEach(function (c) {
                    JSON.parse(c.dataset.tpls || '[]').forEach(function (t) { (by[t] = by[t] || []).push(c.dataset.name); });
                });
            }
            box.querySelectorAll('.misdoc-t').forEach(function (l) {
                var c = l.querySelector('input'), b = l.querySelector('.misdoc-inset'), names = by[c.value];
                if (names) {
                    if (!c.disabled) { c.dataset.own = c.checked ? '1' : ''; }
                    c.checked = true; c.disabled = true;
                    b.hidden = false; b.textContent = 'в наборе: ' + names.join(', ');
                } else {
                    if (c.disabled) { c.disabled = false; c.checked = c.dataset.own === '1'; }
                    b.hidden = true;
                }
            });
        }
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
                    if (!l.classList.contains('misdoc-off') && !c.disabled) { vm++; if (c.checked) { vn++; } }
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
                e.target.closest('.misdoc-grp').querySelectorAll('.misdoc-t:not(.misdoc-off) input:not(:disabled)').forEach(function (c) { c.checked = e.target.checked; });
            }
            apply();
        });
        if (setsBox) { setsBox.addEventListener('change', function () { applySets(); apply(); }); }
        if (q) { q.addEventListener('input', filter); }
        if (fOff) { fOff.addEventListener('change', filter); }
        if (fNew) { fNew.addEventListener('change', filter); }
        box.addEventListener('toggle', function (e) {
            if (!lastNarrow && e.target.classList && e.target.classList.contains('misdoc-grp')) { e.target.dataset.open0 = e.target.open ? '1' : ''; }
        }, true);
        // при сохранении — отмеченные шаблоны (кроме взятых из наборов) и выбранные наборы
        box.closest('form').addEventListener('submit', function () {
            var out = document.getElementById('misdoc-tpl-post'), add = function (name, v) {
                var i = document.createElement('input'); i.type = 'hidden'; i.name = name; i.value = v; out.appendChild(i);
            };
            out.innerHTML = '';
            add(box.dataset.name, '__none');
            box.querySelectorAll('.misdoc-t input:checked:not(:disabled)').forEach(function (c) { add(box.dataset.name, c.value); });
            box.querySelectorAll('.misdoc-t input:disabled').forEach(function (c) { if (c.dataset.own === '1') { add(box.dataset.name, c.value); } }); // своё отмеченное, которое сейчас и в наборе, — тоже
            if (setsBox) {
                add(box.dataset.setName, '__none');
                setsBox.querySelectorAll('input:checked').forEach(function (c) { add(box.dataset.setName, c.value); });
            }
        });
        applySets();
        filter();
    })();
    </script>
