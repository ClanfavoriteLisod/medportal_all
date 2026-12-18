<?php
// namespace frontend\views\patient-merge

use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\data\ActiveDataProvider $provider done — пары персон (source_*, target_*, operation_id, completed_at); active/rejected — операции объединения */
/** @var string $filter */
/** @var string $q */
/** @var array<string,int> $counts */

$this->title = Yii::t('medadmin', 'Объединённые персоны');
$this->params['breadcrumbs'][] = $this->title;
$labels = require dirname(__DIR__) . '/patient-import-issue/_labels.php';
$filters = ['done' => Yii::t('medadmin', 'Объединены'), 'active' => Yii::t('medadmin', 'Объединяются'), 'rejected' => Yii::t('medadmin', 'Отклонены')];
$moid = static fn (?string $m): string => (string) preg_replace('/#merged\d+$/', '', (string) $m);
$who = static function (array $r, string $side) use ($moid): string {
    $id = (int) $r[$side . '_id'];
    $name = trim((string) $r[$side . '_name']);

    return Html::a(Html::encode($name !== '' ? $name : '#' . $id), ['patient/view', 'id' => $id]) . '<div class="small text-muted">' . ($name !== '' ? '#' . $id . ' · ' : '') . Html::encode($moid($r[$side . '_moid'])) . '</div>';
};
?>
<div class="ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1><?= Html::encode($this->title) ?></h1>
        <p class="text-muted"><?= Yii::t('medadmin', 'Кого с кем объединили: данные исходной персоны перешли к основной. Исходная остаётся в клинике с пометкой, чтобы старые ссылки и события вели на основную.') ?></p>
        <div class="ma-pills">
            <?php foreach ($filters as $code => $label): ?>
                <?= Html::a(Html::encode($label) . ' <span class="badge text-bg-light">' . (int) ($counts[$code] ?? 0) . '</span>', ['index', 'filter' => $code, 'q' => $q !== '' ? $q : null], ['class' => 'btn btn-sm ' . ($filter === $code ? 'btn-primary' : 'btn-outline-secondary')]) ?>
            <?php endforeach; ?>
            <?= Html::beginForm(['index'], 'get', ['class' => 'd-inline-block ms-2']) ?>
            <?= Html::hiddenInput('filter', $filter) ?>
            <?= Html::textInput('q', $q, ['class' => 'form-control form-control-sm d-inline-block w-auto', 'placeholder' => Yii::t('medadmin', 'ФИО, MOID или #')]) ?>
            <?= Html::endForm() ?>
            <?= Html::a(Yii::t('medadmin', 'Связь только в старой МИС — Excel'), ['archive-xlsx'], ['class' => 'btn btn-sm btn-outline-primary ms-2', 'title' => Yii::t('medadmin', 'Карточки старой МИС, связь которых не повторена в рабочей МИС: все карточки обеих персон и объединены ли они')]) ?>
        </div>
    </div></div>

    <?php if ($provider->getCount() === 0): ?>
        <div class="text-muted"><?= Yii::t('medadmin', 'Нет записей.') ?></div>
    <?php else: ?>
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr>
            <th><?= Yii::t('medadmin', 'Когда') ?></th>
            <th><?= Yii::t('medadmin', 'Исходная персона') ?></th>
            <th></th>
            <th><?= Yii::t('medadmin', 'Основная персона') ?></th>
            <th><?= $filter === 'done' ? Yii::t('medadmin', 'Как') : Yii::t('medadmin', 'Состояние') ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($provider->getModels() as $r): ?>
            <tr>
                <?php if ($filter === 'done'): ?>
                    <td class="small"><?= Html::encode(date('d.m.Y H:i', (int) ($r['completed_at'] ?? 0 ?: $r['merged_at']))) ?></td>
                    <td><?= $who($r, 'source') ?><div class="small text-muted"><?= Yii::t('medadmin', 'создана {date}', ['date' => date('d.m.Y', (int) $r['source_created'])]) ?></div></td>
                    <td class="text-muted">→</td>
                    <td><?= $who($r, 'target') ?><?php if ($r['target_merged_into']): ?><div class="small text-danger"><?= Yii::t('medadmin', 'объединена в #{id}', ['id' => (int) $r['target_merged_into']]) ?></div><?php endif; ?></td>
                    <td class="small"><?= !empty($r['mis_source']) ? Yii::t('medadmin', 'объединено в МИС: № {from} → № {to}', ['from' => Html::encode($r['mis_source']), 'to' => Html::encode($r['mis_target'])])
                        : (($r['basis'] ?? null) === 'archive_link' ? Yii::t('medadmin', 'связь в старой МИС') : (!empty($r['operation_id']) ? Yii::t('medadmin', 'объединение персон') : Yii::t('medadmin', 'импорт МИС (до 16.12.2026)'))) ?></td>
                <?php else: ?>
                    <td class="small"><?= Html::encode(date('d.m.Y H:i', (int) $r['created_at'])) ?><div class="text-muted"><?= Yii::t('medadmin', 'изменено {date}', ['date' => date('d.m.Y H:i', (int) $r['updated_at'])]) ?></div></td>
                    <td><?= $who($r, 'source') ?></td>
                    <td class="text-muted">→</td>
                    <td><?= $who($r, 'target') ?></td>
                    <td class="small"><?= Html::encode($labels['operation'][$r['status']] ?? (string) $r['status']) ?><?= $r['error_code'] ? '<div class="text-danger">' . Html::encode((string) $r['error_code']) . '</div>' : '' ?><?= ($r['basis'] ?? null) === 'archive_link' ? '<div class="text-muted">' . Yii::t('medadmin', 'связь в старой МИС') . '</div>' : (($r['basis'] ?? null) === 'mis_merge' ? '<div class="text-muted">' . Yii::t('medadmin', 'объединено в МИС') . '</div>' : '') ?></td>
                <?php endif; ?>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
    <div class="mt-3"><?= LinkPager::widget(['pagination' => $provider->pagination]) ?></div>
    <?php endif; ?>
</div>
