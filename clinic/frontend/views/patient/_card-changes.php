<?php
// namespace frontend\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array{rows: array, admins: array<string,string>} $changes история изменений карточек МИС (spec/PATIENT-CARD-HISTORY.md) */
/** @var array<int,common\models\Branch> $branches */

$labels = [
    'fullname' => Yii::t('medadmin', 'ФИО'), 'dob' => Yii::t('medadmin', 'Дата рождения'), 'sex' => Yii::t('medadmin', 'Пол'),
    'email' => Yii::t('medadmin', 'E-mail'), 'country' => Yii::t('medadmin', 'Страна'), 'county' => Yii::t('medadmin', 'Область'), 'city' => Yii::t('medadmin', 'Город'),
    'alive' => Yii::t('medadmin', 'Жив'), 'is_test' => Yii::t('medadmin', 'Тестовый'), 'admin_staff_id' => Yii::t('medadmin', 'Администратор'),
    'moid' => 'MOID', 'branch_moid' => Yii::t('medadmin', 'Связь с другой МИС'), 'provider_ref' => Yii::t('medadmin', 'Внешний ИД'),
];
$sources = ['import' => Yii::t('medadmin', 'импорт МИС'), 'archive' => Yii::t('medadmin', 'архивная МИС'), 'decision' => Yii::t('medadmin', 'решение по проблемной карточке'), 'merge' => Yii::t('medadmin', 'объединение персон')];
$value = static function (string $field, ?string $v, int $branch) use ($changes): string {
    if ($v === null || $v === '') {
        return '—';
    }
    if ($field === 'alive' || $field === 'is_test') {
        return $v === '1' ? Yii::t('medadmin', 'да') : Yii::t('medadmin', 'нет');
    }
    if ($field === 'admin_staff_id') {
        return $changes['admins'][$branch . '|' . $v] ?? $v;
    }

    return \common\components\mis\CharsetFix::repairRuns($v);
};
?>
<details class="border-top px-3 py-2">
    <summary class="small text-muted"><?= Yii::t('medadmin', 'История изменений из МИС ({n})', ['n' => count($changes['rows'])]) ?></summary>
    <div class="table-responsive mt-2"><table class="table table-sm align-middle mb-0 small">
        <tbody>
        <?php foreach ($changes['rows'] as $r): $b = $branches[(int) $r['branch_id']] ?? null; ?>
            <tr>
                <td class="text-nowrap text-muted"><?= Html::encode(date('d.m.Y H:i', (int) $r['created_at'])) ?></td>
                <td class="text-nowrap"><?= Html::encode($b !== null ? $b->name : '#' . $r['branch_id']) ?> <span class="text-muted">№ <?= Html::encode((string) $r['mis_pt_id']) ?></span></td>
                <td>
                    <?php if ($r['kind'] === 'added'): ?>
                        <?= Yii::t('medadmin', 'карточка добавлена') ?><?php $f = $r['changes']; ?>
                        <span class="text-muted"><?= Html::encode(implode(' · ', array_filter([$value('fullname', $f['fullname'][1] ?? null, (int) $r['branch_id']), $f['dob'][1] ?? null]))) ?></span>
                    <?php elseif ($r['kind'] === 'moved'): ?>
                        <?= Yii::t('medadmin', 'карточка перешла от персоны #{from} к #{to}', ['from' => (int) ($r['changes']['patient'][0] ?? 0), 'to' => (int) ($r['changes']['patient'][1] ?? 0)]) ?>
                    <?php else: ?>
                        <?php foreach ($r['changes'] as $field => [$old, $new]): ?>
                            <div><?= Html::encode($labels[$field] ?? $field) ?>: <span class="text-muted"><?= Html::encode($value($field, $old, (int) $r['branch_id'])) ?></span> → <?= Html::encode($value($field, $new, (int) $r['branch_id'])) ?></div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </td>
                <td class="text-muted text-nowrap"><?= Html::encode($sources[$r['source']] ?? $r['source']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</details>
