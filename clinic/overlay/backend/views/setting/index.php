<?php
// namespace backend\views\setting

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array $tabs вкладки: title, total, changed, groups[id] => title, rows, advanced */
/** @var string $tab активная вкладка */

$this->title = 'Настройки системы';
$this->params['breadcrumbs'][] = $this->title;

/** Одна строка настройки: подпись, поле значения и сброс. */
$renderRow = static function (array $row, string $tab, string $gid): string {
    $def = $row['def'];
    $name = $row['name'];
    $meta = Html::encode($name) . (!empty($def['ref']) ? ' · ТЗ: ' . Html::encode($def['ref']) : '') . (isset($def['min'], $def['max']) ? ' · от ' . (int) $def['min'] . ' до ' . (int) $def['max'] : '');
    if ($def['type'] === 'bool') {
        $input = Html::dropDownList('value', $row['value'] ? '1' : '0', ['1' => 'да', '0' => 'нет'], ['class' => 'form-select form-select-sm']);
    } elseif ($def['type'] === 'enum') {
        $input = Html::dropDownList('value', (string) $row['value'], $def['options'], ['class' => 'form-select form-select-sm']);
    } elseif ($def['type'] === 'text') {
        $input = Html::textarea('value', (string) $row['value'], ['class' => 'form-control form-control-sm', 'rows' => 10]);
    } else {
        $input = Html::textInput('value', (string) $row['value'], ['class' => 'form-control form-control-sm']);
    }
    $html = '<tr><td class="ps-3">' . Html::encode($def['label']) . '<div class="small text-muted">' . $meta . '</div>';
    if (!empty($def['help'])) {
        $html .= '<div class="small text-muted mt-1" style="white-space:pre-line">' . Html::encode($def['help']) . '</div>';
    }
    $html .= '</td><td>' . Html::beginForm(['save'], 'post', ['class' => 'd-flex gap-2']) . Html::hiddenInput('name', $name) . Html::hiddenInput('tab', $tab) . Html::hiddenInput('group', $gid)
        . $input . Html::submitButton('Сохранить', ['class' => 'btn btn-sm btn-primary']) . Html::endForm() . '</td><td class="pe-3">';
    if ($row['customized']) {
        $html .= Html::beginForm(['reset'], 'post', ['class' => 'd-inline']) . Html::hiddenInput('name', $name) . Html::hiddenInput('tab', $tab) . Html::hiddenInput('group', $gid)
            . Html::submitButton('Вернуть умолчание', ['class' => 'btn btn-link btn-sm p-0']) . Html::endForm();
    }

    return $html . '</td></tr>';
};
$head = '<colgroup><col><col style="width:21rem"><col style="width:8rem"></colgroup><thead><tr><th class="ps-3">Параметр</th><th>Значение</th><th class="pe-3"></th></tr></thead>';
$notes = [
    'portal' => 'Эти настройки задаются здесь и сами передаются порталу пациента: на самом портале настроек нет.',
    'clinic' => 'Настройки работы клиники: PACS, архивы, МИС, SMS, проверка отправок. Портал их не использует.',
];
?>
<div class="setting-index">

    <h1><?= Html::encode($this->title) ?></h1>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <ul class="nav nav-tabs mb-3">
        <?php foreach ($tabs as $id => $t): ?>
            <li class="nav-item">
                <?= Html::a(Html::encode($t['title']) . ' <span class="badge text-bg-light">' . (int) $t['total'] . '</span>' . ($t['changed'] ? ' <span class="badge text-bg-warning" title="Изменено относительно умолчаний">' . (int) $t['changed'] . '</span>' : ''), ['index', 'tab' => $id], ['class' => 'nav-link' . ($id === $tab ? ' active' : '')]) ?>
            </li>
        <?php endforeach; ?>
    </ul>
    <p class="text-muted"><?= Html::encode($notes[$tab] ?? '') ?> Изменённые значения отмечены; каждое изменение пишется в журнал аудита.</p>

    <?php foreach ($tabs[$tab]['groups'] as $gid => $g): ?>
        <?php if ($g['rows'] === [] && $g['advanced'] === []) { continue; } ?>
        <div class="card mb-3" id="g-<?= Html::encode($gid) ?>">
            <div class="card-header fw-semibold"><?= Html::encode($g['title']) ?></div>
            <div class="card-body p-0">
                <?php if ($g['rows'] !== []): ?>
                    <table class="table table-striped table-sm mb-0 align-middle" style="table-layout:fixed"><?= $head ?><tbody>
                        <?php foreach ($g['rows'] as $row): ?><?= $renderRow($row, $tab, $gid) ?><?php endforeach; ?>
                    </tbody></table>
                <?php endif; ?>
                <?php if ($g['advanced'] !== []): ?>
                    <?php $open = false; foreach ($g['advanced'] as $row) { $open = $open || $row['customized']; } ?>
                    <details class="border-top"<?= $open ? ' open' : '' ?>>
                        <summary class="px-3 py-2 text-muted small">Дополнительно (<?= count($g['advanced']) ?>): обычно менять не нужно</summary>
                        <table class="table table-striped table-sm mb-0 align-middle" style="table-layout:fixed"><?= $head ?><tbody>
                            <?php foreach ($g['advanced'] as $row): ?><?= $renderRow($row, $tab, $gid) ?><?php endforeach; ?>
                        </tbody></table>
                    </details>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>
