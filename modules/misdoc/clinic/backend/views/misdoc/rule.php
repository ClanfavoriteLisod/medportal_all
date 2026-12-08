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
$inX = array_flip($model->exceptList);
$inK = array_flip($model->kindList);
?>
<div class="misdoc-rule">
    <h1 class="h3"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small">
        <?= $take ? 'Документы МИС, подходящие под условия, воркер берёт в карточку пациента (или не берёт — «не брать», чтобы исключить часть из правила ниже).'
            : 'Для документов, взятых автоматически: публиковать пациенту, не публиковать или «как в МИС» — опубликовать, если в шаблоне МИС «Відправляти при затвердженні» и документ затверджений. Неподтверждённые в МИС не публикуются; снятие подтверждения в МИС снимает публикацию.' ?>
        Шаблоны выбираются по видам МИС: галочка вида берёт весь вид (и новые шаблоны, которые в нём появятся), снятые внутри него шаблоны — исключения. Без галочки вида — только отмеченные шаблоны. Статусы и «отправлен» — дополнительные условия. Пустой список — любое значение.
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
                <input type="search" class="form-control form-control-sm ms-auto" style="max-width:16rem" placeholder="поиск шаблона" id="misdoc-tpl-q">
            </div>
            <div class="border rounded p-2" style="max-height:32rem;overflow:auto" id="misdoc-tpl">
                <?php if ($groups === []): ?><div class="text-muted small">Шаблонов нет.</div><?php endif; ?>
                <?php foreach ($groups as $k => $g):
                    $k = (string) $k;
                    $real = $k !== '__missing' && $k !== ''; // «без вида» и «нет в МИС» — без галочки вида
                    $gOn = $real && isset($inK[$k]);
                    $open = $gOn || array_intersect_key($g['tpls'], $inT + $inX) !== [];
                    ?>
                    <details class="misdoc-grp" data-k="<?= Html::encode($k) ?>"<?= $open ? ' open' : '' ?>>
                        <summary class="d-flex align-items-center gap-2">
                            <span class="misdoc-arrow" aria-hidden="true">&#9656;</span>
                            <?php if ($real): ?>
                                <input type="checkbox" class="form-check-input m-0 misdoc-gk" value="<?= Html::encode($k) ?>"<?= $gOn ? ' checked' : '' ?> title="весь вид, включая новые шаблоны">
                            <?php endif; ?>
                            <span class="fw-semibold"><?= Html::encode($g['name']) ?></span>
                            <span class="small text-muted misdoc-gc"></span>
                        </summary>
                        <div class="misdoc-tpls" style="columns:2 22rem">
                            <?php foreach ($g['tpls'] as $tid => $t):
                                $tid = (string) $tid;
                                $on = $gOn ? !isset($inX[$tid]) : isset($inT[$tid]);
                                ?>
                                <label class="d-block misdoc-t" style="break-inside:avoid" data-q="<?= Html::encode(mb_strtolower($t['name'] . ' ' . $tid)) ?>">
                                    <input type="checkbox" class="form-check-input me-1" value="<?= Html::encode($tid) ?>"<?= $on ? ' checked' : '' ?><?= !$real && isset($inX[$tid]) ? ' data-keep="x"' : '' ?>>
                                    <span><?= Html::encode($t['name']) ?></span> <span class="small text-muted">[<?= Html::encode($tid) ?>]<?= $t['off'] ? ' — отключён в МИС' : '' ?></span>
                                    <span class="small text-danger misdoc-x" hidden>— исключён</span>
                                </label>
                            <?php endforeach; ?>
                            <?php if ($g['tpls'] === []): ?><span class="small text-muted">шаблонов нет</span><?php endif; ?>
                        </div>
                    </details>
                <?php endforeach; ?>
            </div>
            <div id="misdoc-tpl-post"></div>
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
        function apply() {
            var total = 0;
            grps.forEach(function (g) {
                var gk = g.querySelector('.misdoc-gk'), on = gk && gk.checked, n = 0, m = 0, x = 0;
                g.querySelectorAll('.misdoc-t').forEach(function (l) {
                    var c = l.querySelector('input'); m++;
                    if (c.checked) { n++; } else if (on) { x++; }
                    l.querySelector('.misdoc-x').hidden = !(on && !c.checked);
                });
                if (gk) { gk.indeterminate = !on && n > 0; }
                g.querySelector('.misdoc-gc').textContent = (on ? 'весь вид' + (x ? ', кроме ' + x : '') + ' · ' : '') + n + ' из ' + m;
                total += n;
            });
            document.getElementById('misdoc-tpl-count').textContent = total ? '(отмечено: ' + total + ')' : '';
        }
        box.addEventListener('click', function (e) {
            if (e.target.classList.contains('misdoc-gk')) { e.stopPropagation(); } // галочка вида не сворачивает группу
        });
        box.addEventListener('change', function (e) {
            if (e.target.classList.contains('misdoc-gk')) { // вид целиком: отметить/снять все его шаблоны
                e.target.closest('.misdoc-grp').querySelectorAll('.misdoc-t input').forEach(function (c) { c.checked = e.target.checked; });
                if (e.target.checked) { e.target.closest('.misdoc-grp').open = true; }
            }
            apply();
        });
        if (q) {
            // апострофы бывают разные (' ’ ʼ `) — сравниваем без различия
            var norm = function (t) { return t.toLowerCase().replace(/[\u0027\u2019\u02BC\u0060\u00B4]/g, "'").replace(/\s+/g, ' ').trim(); };
            box.querySelectorAll('.misdoc-t').forEach(function (l) { l.dataset.q = norm(l.dataset.q); });
            grps.forEach(function (g) { g.dataset.open0 = g.open ? '1' : ''; });
            q.addEventListener('input', function () {
                var s = norm(q.value);
                grps.forEach(function (g) {
                    var any = false;
                    g.querySelectorAll('.misdoc-t').forEach(function (l) {
                        var ok = !s || l.dataset.q.indexOf(s) >= 0;
                        l.classList.toggle('misdoc-off', !ok); // не hidden: у label d-block (display: block !important)
                        any = any || ok;
                    });
                    g.classList.toggle('misdoc-off', !!s && !any);
                    g.open = s ? any : g.dataset.open0 === '1'; // поиск очищен — группы как были
                });
            });
            box.addEventListener('toggle', function (e) { if (!q.value && e.target.classList && e.target.classList.contains('misdoc-grp')) { e.target.dataset.open0 = e.target.open ? '1' : ''; } }, true);
        }
        // при сохранении: отмеченный вид → kindList, снятые в нём → exceptList; без вида — отмеченные шаблоны → templateList
        box.closest('form').addEventListener('submit', function () {
            var out = document.getElementById('misdoc-tpl-post'), add = function (f, v) {
                var i = document.createElement('input'); i.type = 'hidden'; i.name = 'MisdocRule[' + f + '][]'; i.value = v; out.appendChild(i);
            };
            out.innerHTML = '';
            grps.forEach(function (g) {
                var gk = g.querySelector('.misdoc-gk'), on = gk && gk.checked;
                if (on) { add('kindList', gk.value); }
                g.querySelectorAll('.misdoc-t input').forEach(function (c) {
                    if (on && !c.checked) { add('exceptList', c.value); }
                    if (!on && c.checked) { add('templateList', c.value); }
                    if (!on && !c.checked && c.dataset.keep === 'x') { add('exceptList', c.value); } // исключение, которого сейчас не видно в МИС, — не теряем
                });
            });
        });
        apply();
    })();
    </script>
</div>
