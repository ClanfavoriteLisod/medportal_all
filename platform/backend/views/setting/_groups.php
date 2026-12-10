<?php
// namespace backend\views\setting

use yii\helpers\Html;

/** Группы настроек с полями правки — общий вывод для «Настроек системы» и страницы модуля. */
/** @var yii\web\View $this */
/** @var array $groups группа => title, rows, advanced (SettingController::groups) */
/** @var string $module модуль, на страницу которого вернуться после сохранения */

/** Одна строка настройки: подпись, поле значения и сброс. */
$renderRow = static function (array $row, string $gid) use ($module): string {
    $def = $row['def'];
    $name = $row['name'];
    $hidden = Html::hiddenInput('name', $name) . Html::hiddenInput('module', $module) . Html::hiddenInput('group', $gid);
    $meta = Html::encode($name) . (!empty($def['ref']) ? ' · ТЗ: ' . Html::encode($def['ref']) : '') . (isset($def['min'], $def['max']) ? ' · от ' . (int) $def['min'] . ' до ' . (int) $def['max'] : '');
    if (($def['options_from'] ?? null) === 'mail_account') {
        // выбор из почтовых ящиков модуля «Почта»
        $input = Html::dropDownList('value', (string) $row['value'], \common\components\mail\MailAccounts::options(), ['class' => 'form-select form-select-sm']);
    } elseif (($def['options_from'] ?? null) === 'netshare') {
        // выбор из сетевых дисков модуля «Сетевые диски»
        $input = Html::dropDownList('value', (string) $row['value'], ['' => '— не выбран —'] + \common\models\NetShare::options(), ['class' => 'form-select form-select-sm']);
    } elseif (is_string($def['options_from'] ?? null) && str_contains($def['options_from'], '::') && is_callable($def['options_from'])) {
        // выбор из списка, который даёт модуль: 'options_from' => 'Класс::метод', 'options_arg' => аргумент (например, варианты документа)
        $input = Html::dropDownList('value', (string) $row['value'], (array) call_user_func($def['options_from'], $def['options_arg'] ?? null), ['class' => 'form-select form-select-sm']);
    } elseif ($def['type'] === 'bool') {
        $input = Html::dropDownList('value', $row['value'] ? '1' : '0', ['1' => 'да', '0' => 'нет'], ['class' => 'form-select form-select-sm']);
    } elseif ($def['type'] === 'enum') {
        $input = Html::dropDownList('value', (string) $row['value'], $def['options'], ['class' => 'form-select form-select-sm']);
    } elseif ($def['type'] === 'text') {
        $input = Html::textarea('value', (string) $row['value'], ['class' => 'form-control form-control-sm', 'rows' => (int) ($def['rows'] ?? 10)]);
    } else {
        $input = Html::textInput('value', (string) $row['value'], ['class' => 'form-control form-control-sm']);
    }
    $html = '<tr><td class="ps-3">' . Html::encode($def['label']) . '<div class="small text-muted">' . $meta . '</div>';
    if (!empty($def['help'])) {
        $html .= '<div class="small text-muted mt-1" style="white-space:pre-line">' . Html::encode($def['help']) . '</div>';
    }
    $html .= '</td><td>' . Html::beginForm(['/setting/save'], 'post', ['class' => 'd-flex gap-2']) . $hidden
        . $input . Html::submitButton('Сохранить', ['class' => 'btn btn-sm btn-primary']) . Html::endForm() . '</td><td class="pe-3">';
    if ($row['customized']) {
        $html .= Html::beginForm(['/setting/reset'], 'post', ['class' => 'd-inline']) . $hidden
            . Html::submitButton('Вернуть умолчание', ['class' => 'btn btn-link btn-sm p-0']) . Html::endForm();
    }

    return $html . '</td></tr>';
};
$head = '<colgroup><col><col style="width:21rem"><col style="width:8rem"></colgroup><thead><tr><th class="ps-3">Параметр</th><th>Значение</th><th class="pe-3"></th></tr></thead>';
?>
<?php foreach ($groups as $gid => $g): ?>
    <div class="card mb-3" id="g-<?= Html::encode($gid) ?>">
        <div class="card-header fw-semibold"><?= Html::encode($g['title']) ?></div>
        <div class="card-body p-0">
            <?php if (!empty($g['editors'])): // настройки со своим редактором (SettingController::groups, ключ схемы 'editor') ?>
                <div class="px-3 py-2 d-flex flex-wrap gap-2 border-bottom">
                    <?php foreach ($g['editors'] as $label => $route): ?>
                        <?= Html::a(Html::encode($label), $route, ['class' => 'btn btn-sm btn-primary']) ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
            <?php if ($g['rows'] !== []): ?>
                <table class="table table-striped table-sm mb-0 align-middle" style="table-layout:fixed"><?= $head ?><tbody>
                    <?php foreach ($g['rows'] as $row): ?><?= $renderRow($row, $gid) ?><?php endforeach; ?>
                </tbody></table>
            <?php endif; ?>
            <?php if ($g['advanced'] !== []): ?>
                <?php $open = false; foreach ($g['advanced'] as $row) { $open = $open || $row['customized']; } ?>
                <details class="border-top"<?= $open ? ' open' : '' ?>>
                    <summary class="px-3 py-2 text-muted small">Дополнительно (<?= count($g['advanced']) ?>): обычно менять не нужно</summary>
                    <table class="table table-striped table-sm mb-0 align-middle" style="table-layout:fixed"><?= $head ?><tbody>
                        <?php foreach ($g['advanced'] as $row): ?><?= $renderRow($row, $gid) ?><?php endforeach; ?>
                    </tbody></table>
                </details>
            <?php endif; ?>
        </div>
    </div>
<?php endforeach; ?>
