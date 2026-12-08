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
$box = static fn (string $attr, array $items, array $opts = []) => '<div style="max-height:16rem;overflow:auto" class="border rounded p-2"' . ($opts['wrap'] ?? '') . '>'
    . Html::activeCheckboxList($model, $attr, $items, ['unselect' => '__none', 'separator' => '<br>'] + (isset($opts['item']) ? ['item' => $opts['item']] : [])) . '</div>';
$meta = $dicts['tplMeta'] ?? [];
// у шаблона — его вид и папка: отмеченный вид/папка показывает свои шаблоны отмеченными (серым, «через вид/папку»), сами они не сохраняются
$tplItem = static function ($index, $label, $name, $checked, $value) use ($meta) {
    $m = $meta[(string) $value] ?? ['k' => '', 'f' => ''];

    return '<label class="d-block"' . ' data-k="' . Html::encode($m['k']) . '" data-f="' . Html::encode($m['f']) . '">'
        . Html::checkbox($name, $checked, ['value' => $value, 'class' => 'form-check-input me-1']) . Html::encode($label)
        . ' <span class="small text-muted misdoc-via" hidden></span></label>';
};
?>
<div class="misdoc-rule">
    <h1 class="h3"><?= Html::encode($this->title) ?></h1>
    <p class="text-muted small">
        <?= $take ? 'Документы МИС, подходящие под условия, воркер берёт в карточку пациента (или не берёт — «не брать», чтобы исключить часть из правила ниже).'
            : 'Для документов, взятых автоматически: публиковать пациенту, не публиковать или «как в МИС» — опубликовать, если в шаблоне МИС «Відправляти при затвердженні» и документ затверджений. Неподтверждённые в МИС не публикуются; снятие подтверждения в МИС снимает публикацию.' ?>
        Шаблоны, виды и папки складываются: правило берёт отмеченные шаблоны, а также все шаблоны отмеченных видов и папок (и новые, которые в них появятся). Статусы и «отправлен» — дополнительные условия. Пустой список — любое значение.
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
        <div class="col-md-6"><label class="form-label">Шаблоны <span class="small text-muted" id="misdoc-tpl-count"></span></label><?= $box('templateList', $dicts['templates'], ['item' => $tplItem, 'wrap' => ' id="misdoc-tpl"']) ?></div>
        <div class="col-md-3"><label class="form-label">Виды (группы) МИС</label><?= $box('kindList', $dicts['kinds'], ['wrap' => ' id="misdoc-kinds"']) ?></div>
        <div class="col-md-3">
            <label class="form-label">Статусы утверждения</label><?= $box('statusList', $dicts['statuses']) ?>
            <label class="form-label mt-2">Папки</label><?= $box('folderList', $dicts['folders'], ['wrap' => ' id="misdoc-folders"']) ?>
        </div>
    </div>
    <div class="mt-3">
        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
        <?= Html::a('Назад', ['index', 'tab' => 'rules'], ['class' => 'btn btn-outline-secondary']) ?>
    </div>
    <?php ActiveForm::end(); ?>
    <script>
    (function () {
        var tpl = document.getElementById('misdoc-tpl'), kinds = document.getElementById('misdoc-kinds'), folders = document.getElementById('misdoc-folders');
        if (!tpl || !kinds || !folders) { return; }
        var picked = function (box) {
            var out = {};
            box.querySelectorAll('input[type=checkbox]:checked').forEach(function (c) { out[c.value] = true; });
            return out;
        };
        function apply() {
            var k = picked(kinds), f = picked(folders), n = 0;
            tpl.querySelectorAll('label[data-k]').forEach(function (l) {
                var c = l.querySelector('input'), via = l.querySelector('.misdoc-via');
                var byK = k[l.getAttribute('data-k')], byF = f[l.getAttribute('data-f')];
                if (byK || byF) {
                    if (!c.disabled) { c.dataset.own = c.checked ? '1' : ''; }
                    c.checked = true; c.disabled = true; // отмечен через вид/папку: не отправляется, хранится вид/папка
                    via.hidden = false; via.textContent = byK ? '— через вид' : '— через папку';
                } else {
                    if (c.disabled) { c.disabled = false; c.checked = c.dataset.own === '1'; }
                    via.hidden = true;
                }
                if (c.checked) { n++; }
            });
            document.getElementById('misdoc-tpl-count').textContent = n ? '(в правиле: ' + n + ')' : '';
        }
        // отмеченные и сами по себе (не только через вид/папку) — при сохранении отправляются
        tpl.closest('form').addEventListener('submit', function () {
            tpl.querySelectorAll('input[type=checkbox]:disabled').forEach(function (c) { if (c.dataset.own === '1') { c.disabled = false; } });
        });
        kinds.addEventListener('change', apply);
        folders.addEventListener('change', apply);
        tpl.addEventListener('change', apply);
        apply();
    })();
    </script>
</div>
