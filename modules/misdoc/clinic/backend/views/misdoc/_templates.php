<?php
// namespace backend\views\misdoc

use common\models\PatientDocument;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Branch $current */
/** @var array<int,array> $templates */
/** @var array<string,string> $kinds */
/** @var array<string,string> $folders */
/** @var array $parts */
/** @var array<int,common\models\MisdocTemplate> $overrides */
/** @var common\components\misdoc\MisDocSource $source */
/** @var string $q */
/** @var string $kind */

$types = PatientDocument::typeLabels();
// берётся ли подтверждённый документ по шаблону правилами автозабора (подразделение — текущее)
\common\models\MisdocRule::reset();
$covered = static function (int $id, array $t) use ($current): bool {
    $r = \common\models\MisdocRule::first(\common\models\MisdocRule::TAKE, (int) $current->id, ['template_id' => $id, 'kind' => $t['kind'], 'folder' => $t['folder'], 'status' => 'APR', 'sent' => false]);

    return $r !== null && $r->action === 'yes';
};
$noRule = (bool) Yii::$app->request->get('norule');
$list = array_filter($templates, static function ($t, $id) use ($q, $kind, $overrides, $noRule, $covered) {
    return ($t['can_create'] || isset($overrides[$id])) && ($kind === '' || $t['kind'] === $kind)
        && ($q === '' || mb_stripos($t['name'], $q) !== false || (string) $id === $q)
        && (!$noRule || ($t['can_create'] && !$covered((int) $id, $t)));
}, ARRAY_FILTER_USE_BOTH);
$uncovered = count(array_filter($templates, static fn ($t, $id) => $t['can_create'] && !$covered((int) $id, $t), ARRAY_FILTER_USE_BOTH));
$orphans = array_diff_key($overrides, $templates); // наши настройки шаблонов, которых в МИС больше нет
uasort($list, static fn ($a, $b) => strcasecmp($a['name'], $b['name']));
$mode = ['mis' => null, 'none' => 'без', 'part' => 'своя'];
?>
<?= Html::beginForm(['index'], 'get', ['class' => 'row g-2 mb-2']) ?>
    <?= Html::hiddenInput('branch', $current->id) ?><?= Html::hiddenInput('tab', 'templates') ?>
    <div class="col-auto"><?= Html::textInput('q', $q, ['class' => 'form-control form-control-sm', 'placeholder' => 'название или № шаблона']) ?></div>
    <div class="col-auto"><?= Html::dropDownList('kind', $kind, ['' => 'все виды'] + $kinds, ['class' => 'form-select form-select-sm']) ?></div>
    <div class="col-auto align-self-center"><label class="small"><?= Html::checkbox('norule', $noRule, ['value' => 1, 'class' => 'form-check-input']) ?> только не берущиеся правилами (<?= $uncovered ?>)</label></div>
    <div class="col-auto"><?= Html::submitButton('Показать', ['class' => 'btn btn-sm btn-outline-secondary']) ?></div>
    <div class="col-auto small text-muted align-self-center">шаблонов: <?= count($list) ?> (только те, по которым в МИС создаются документы)</div>
<?= Html::endForm() ?>
<p class="small text-muted">«Как в МИС» — колонтитулы для надсилання поштою, номера страниц и представление для отправки из настроек шаблона в МИС (вкладка «Друк»). Переопределения — «Настроить».</p>
<table class="table table-sm align-middle">
    <thead><tr><th>№</th><th>Шаблон</th><th>Вид / папка</th><th>Как в МИС (почта)</th><th>У нас</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($list as $id => $t): $o = $overrides[$id] ?? null; ?>
        <tr id="tpl-<?= (int) $id ?>">
            <td class="small"><?= (int) $id ?></td>
            <td><?= Html::encode($t['name']) ?><?= !$t['can_create'] ? ' <span class="badge text-bg-warning">отключён в МИС</span>' : (!$covered((int) $id, $t) ? ' <span class="badge text-bg-light border" title="Подтверждённые документы по шаблону правила автозабора не берут (их можно взять вручную)">нет правила автозабора</span>' : '') ?></td>
            <td class="small"><?= Html::encode($kinds[$t['kind']] ?? $t['kind']) ?><div class="text-muted"><?= Html::encode($folders[$t['folder']] ?? $t['folder']) ?></div></td>
            <td class="small"><?php
                try {
                    echo $t['version_id'] ? Html::encode($source->layout($t['version_id'])->summary($parts)) : '<span class="text-muted">нет версии</span>';
                } catch (\Throwable $e) {
                    echo '<span class="text-danger">' . Html::encode(mb_strimwidth($e->getMessage(), 0, 120, '…')) . '</span>';
                } ?></td>
            <td class="small">
                <?php if ($o === null): ?><span class="text-muted">как в МИС</span><?php else: ?>
                    <?= $o->doc_type ? 'тип: ' . Html::encode($types[$o->doc_type] ?? $o->doc_type) . '<br>' : '' ?>
                    <?= $o->header_mode !== 'mis' ? 'шапка: ' . ($o->header_mode === 'none' ? 'без' : Html::encode($parts['header'][(int) $o->header_id] ?? ('№ ' . $o->header_id))) . '<br>' : '' ?>
                    <?= $o->footer_mode !== 'mis' ? 'подвал: ' . ($o->footer_mode === 'none' ? 'без' : Html::encode($parts['footer'][(int) $o->footer_id] ?? ('№ ' . $o->footer_id))) . '<br>' : '' ?>
                    <?= $o->page_numbers !== 'mis' ? 'номера: ' . ($o->page_numbers === 'on' ? 'да' : 'нет') . '<br>' : '' ?>
                    <?= $o->first_page !== 'mis' ? '1-я страница: ' . ($o->first_page === 'on' ? 'с колонтитулами' : 'без') : '' ?>
                <?php endif; ?>
            </td>
            <td class="text-end text-nowrap">
                <?= Html::a('Настроить', ['template', 'branch' => $current->id, 'id' => $id], ['class' => 'btn btn-sm btn-outline-secondary']) ?>
                <?= Html::a('Просмотр', ['preview', 'branch' => $current->id, 'id' => $id], ['class' => 'btn btn-sm btn-outline-primary', 'target' => '_blank', 'rel' => 'noopener', 'title' => 'Последний документ по шаблону, как его соберём мы (PDF)']) ?>
            </td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php if ($orphans !== []): ?>
    <h2 class="h6 mt-3">Настройки шаблонов, которых больше нет в МИС</h2>
    <table class="table table-sm align-middle">
        <tbody>
        <?php foreach ($orphans as $id => $o): ?>
            <tr>
                <td class="small">№ <?= (int) $id ?></td>
                <td class="small text-muted">шаблон удалён в МИС — настройки не используются<?= $o->doc_type ? ' (тип: ' . Html::encode($types[$o->doc_type] ?? $o->doc_type) . ')' : '' ?></td>
                <td class="text-end"><?= Html::beginForm(['template-forget', 'branch' => $current->id, 'id' => $id], 'post', ['onsubmit' => "return confirm('Удалить наши настройки шаблона № " . (int) $id . "?')"]) ?><?= Html::submitButton('Удалить', ['class' => 'btn btn-sm btn-outline-danger']) ?><?= Html::endForm() ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
