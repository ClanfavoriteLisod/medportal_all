<?php
// namespace backend\views\mis-doc-part

use common\models\MisDocPart;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Branch[] $branches подразделения с настроенной МИС */
/** @var common\models\Branch|null $current */
/** @var array<int,common\models\MisDocLayout> $layouts template_id => выбор (0 — по умолчанию) */
/** @var list<array{id:int,kind:string,mis_id:int,name:string,synced_at:int}> $parts */
/** @var int|null $syncedAt */

$this->title = 'Шапки документов МИС';
$this->params['breadcrumbs'][] = $this->title;

$opts = ['header' => [], 'footer' => []];
foreach ($parts as $p) {
    $opts[$p['kind']][(int) $p['mis_id']] = $p['name'] . ' (№ ' . $p['mis_id'] . ')';
}
$def = $layouts[0] ?? null;
$templates = array_filter($layouts, static fn ($l) => (int) $l->template_id !== 0);
uasort($templates, static fn ($a, $b) => strcasecmp($a->template_name, $b->template_name));
$label = static fn (string $kind, ?int $id): string => $id ? ($opts[$kind][$id] ?? '№ ' . $id . ' (нет в загруженных)') : ($kind === 'header' ? 'без шапки' : 'без подвала');
?>
<div class="mis-doc-part-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        МИС не хранит, какие шапка и подвал у документа, — их выбирают здесь. «Загрузить из МИС» читает все шапки и подвалы подразделения
        и список шаблонов документов (<code>php yii mis/doc-parts &lt;подразделение&gt;</code>). В документы, которые берутся в карточку пациента,
        подставляются: выбор для шаблона документа, иначе — по умолчанию. При «Взять» шапку и подвал можно сменить для одного документа.
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($current === null): ?>
        <div class="alert alert-info">Нет подразделений с настроенной МИС (<?= Html::a('Подразделения', ['branch/index']) ?>).</div>
    <?php else: ?>
        <?php if (count($branches) > 1): ?>
            <ul class="nav nav-tabs mb-3">
                <?php foreach ($branches as $b): ?>
                    <li class="nav-item"><?= Html::a(Html::encode($b->name), ['index', 'branch' => $b->id], ['class' => 'nav-link' . ((int) $b->id === (int) $current->id ? ' active' : '')]) ?></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <div class="d-flex align-items-center gap-3 mb-3">
            <?= Html::beginForm(['sync', 'branch' => $current->id], 'post') ?>
                <?= Html::submitButton('Загрузить из МИС', ['class' => 'btn btn-outline-primary']) ?>
            <?= Html::endForm() ?>
            <span class="text-muted small">
                <?= $syncedAt ? 'Загружено ' . date('d.m.Y H:i', $syncedAt) . ': шапок ' . count($opts['header']) . ', подвалов ' . count($opts['footer']) . ', шаблонов ' . count($templates) : 'Ещё не загружалось.' ?>
            </span>
        </div>

        <?php if ($parts !== []): ?>
            <div class="card mb-3">
                <div class="card-header">Загруженные из МИС</div>
                <div class="card-body p-0">
                    <table class="table table-sm mb-0">
                        <thead><tr><th class="ps-3">Вид</th><th>№ в МИС</th><th>Название</th><th class="pe-3"></th></tr></thead>
                        <tbody>
                        <?php foreach ($parts as $p): ?>
                            <tr>
                                <td class="ps-3"><?= $p['kind'] === MisDocPart::HEADER ? 'шапка' : 'подвал' ?></td>
                                <td><?= (int) $p['mis_id'] ?></td>
                                <td><?= Html::encode($p['name']) ?></td>
                                <td class="pe-3 text-end"><?= Html::a('Просмотр', ['preview', 'id' => $p['id']], ['target' => '_blank', 'rel' => 'noopener']) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

        <?= Html::beginForm(['save', 'branch' => $current->id], 'post') ?>
        <div class="card mb-3">
            <div class="card-header">По умолчанию для подразделения</div>
            <div class="card-body row g-2">
                <div class="col-md-6">
                    <label class="form-label">Шапка</label>
                    <?= Html::dropDownList('layout[0][header]', (int) ($def->header_id ?? 0), [0 => 'без шапки'] + $opts['header'], ['class' => 'form-select']) ?>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Подвал</label>
                    <?= Html::dropDownList('layout[0][footer]', (int) ($def->footer_id ?? 0), [0 => 'без подвала'] + $opts['footer'], ['class' => 'form-select']) ?>
                </div>
            </div>
        </div>

        <?php if ($templates !== []): ?>
            <div class="card mb-3">
                <div class="card-header d-flex align-items-center gap-2">
                    <span>По шаблонам документов</span>
                    <input type="search" id="mis-tpl-filter" class="form-control form-control-sm ms-auto" style="max-width:18rem" placeholder="поиск шаблона">
                    <label class="small text-nowrap"><input type="checkbox" id="mis-tpl-own" class="form-check-input"> только свои</label>
                </div>
                <div class="card-body p-0" style="max-height:60vh;overflow:auto">
                    <table class="table table-sm align-middle mb-0">
                        <thead><tr><th class="ps-3">Шаблон</th><th>Шапка</th><th class="pe-3">Подвал</th></tr></thead>
                        <tbody>
                        <?php foreach ($templates as $l): $own = $l->header_id !== null || $l->footer_id !== null; ?>
                            <tr data-name="<?= Html::encode(mb_strtolower($l->template_name)) ?>" data-own="<?= $own ? '1' : '' ?>">
                                <td class="ps-3"><?= Html::encode($l->template_name !== '' ? $l->template_name : 'шаблон № ' . $l->template_id) ?> <span class="text-muted small">№ <?= (int) $l->template_id ?></span></td>
                                <?php foreach (['header', 'footer'] as $k): $v = $l->{$k . '_id'}; ?>
                                    <td<?= $k === 'footer' ? ' class="pe-3"' : '' ?>>
                                        <?= Html::dropDownList("layout[{$l->template_id}][{$k}]", $v === null ? '' : (string) (int) $v,
                                            ['' => 'как по умолчанию (' . $label($k, $def ? ($k === 'header' ? $def->header_id : $def->footer_id) : null) . ')', '0' => $k === 'header' ? 'без шапки' : 'без подвала'] + $opts[$k],
                                            ['class' => 'form-select form-select-sm', 'data-orig' => $v === null ? '' : (string) (int) $v]) ?>
                                    </td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        <?php endif; ?>

        <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
        <?= Html::endForm() ?>
    <?php endif; ?>
</div>
<script>
(function () {
    var q = document.getElementById('mis-tpl-filter'), own = document.getElementById('mis-tpl-own');
    if (!q) { return; }
    function apply() {
        var t = q.value.trim().toLowerCase();
        document.querySelectorAll('tr[data-name]').forEach(function (tr) {
            tr.hidden = (t !== '' && tr.getAttribute('data-name').indexOf(t) < 0) || (own.checked && !tr.getAttribute('data-own'));
        });
    }
    q.addEventListener('input', apply);
    own.addEventListener('change', apply);
    // шаблонов в МИС могут быть сотни: отправляются только изменённые строки (ограничение PHP max_input_vars)
    q.closest('form').addEventListener('submit', function () {
        this.querySelectorAll('select[data-orig]').forEach(function (s) {
            var row = s.closest('tr'), changed = false;
            row.querySelectorAll('select[data-orig]').forEach(function (x) { if (x.value !== x.getAttribute('data-orig')) { changed = true; } });
            if (!changed) { s.disabled = true; }
        });
    });
})();
</script>
