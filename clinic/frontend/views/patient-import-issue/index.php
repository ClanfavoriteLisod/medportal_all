<?php
// namespace frontend\views\patient-import-issue

use yii\bootstrap5\LinkPager;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var yii\data\ArrayDataProvider $provider строки patient_import_issue + card (снимок карточки МИС) */
/** @var string $filter */
/** @var int $branch */
/** @var array<int,string> $branches */
/** @var array<string,int> $counts */
/** @var array<int,string> $names */

$this->title = Yii::t('medadmin', 'Проблемные карточки МИС');
$this->params['breadcrumbs'][] = $this->title;
$labels = require __DIR__ . '/_labels.php';
$filters = ['review' => Yii::t('medadmin', 'На проверке'), 'waiting' => Yii::t('medadmin', 'Ждут обработки'), 'skipped' => Yii::t('medadmin', 'Пропущенные'), 'resolved' => Yii::t('medadmin', 'Решённые')];
$person = static fn (?int $id): string => $id ? Html::a(Html::encode(($names[$id] ?? '') !== '' ? $names[$id] : '#' . $id), ['patient/view', 'id' => $id]) : '—';
?>
<div class="ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
        <h1><?= Html::encode($this->title) ?></h1>
        <p class="text-muted"><?= Yii::t('medadmin', 'Карточки из МИС, которые импорт не смог привязать к персоне сам: личность не подтверждена, связь в МИС ведёт к другой персоне или объединение отклонено. Откройте карточку, сравните с найденными персонами и примите решение. Объединить персоны в обход проверки нельзя: исправьте данные в МИС и нажмите «Повторить».') ?></p>
        <div class="ma-pills">
            <?php foreach ($filters as $code => $label): ?>
                <?= Html::a(Html::encode($label) . ' <span class="badge text-bg-light">' . (int) ($counts[$code] ?? 0) . '</span>', ['index', 'filter' => $code, 'branch' => $branch ?: null], ['class' => 'btn btn-sm ' . ($filter === $code ? 'btn-primary' : 'btn-outline-secondary')]) ?>
            <?php endforeach; ?>
            <?php if (count($branches) > 1): ?>
                <?= Html::beginForm(['index'], 'get', ['class' => 'd-inline-block ms-2']) ?>
                <?= Html::hiddenInput('filter', $filter) ?>
                <?= Html::dropDownList('branch', $branch ?: null, $branches, ['prompt' => Yii::t('medadmin', 'Все подразделения'), 'class' => 'form-select form-select-sm d-inline-block w-auto', 'onchange' => 'this.form.submit()']) ?>
                <?= Html::endForm() ?>
            <?php endif; ?>
            <?= Html::a(Yii::t('medadmin', 'Скачать Excel'), ['xlsx', 'filter' => $filter, 'branch' => $branch ?: null], ['class' => 'btn btn-sm btn-outline-primary ms-2', 'title' => Yii::t('medadmin', 'Список этого фильтра: причина и все карточки (из МИС и найденных персон)')]) ?>
        </div>
    </div></div>

    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <?php if ($provider->getCount() === 0): ?>
        <div class="text-muted"><?= Yii::t('medadmin', 'Нет карточек.') ?></div>
    <?php else: ?>
    <div class="card"><div class="table-responsive"><table class="table table-sm align-middle mb-0">
        <thead><tr>
            <th><?= Yii::t('medadmin', 'Карточка МИС') ?></th>
            <th><?= Yii::t('medadmin', 'ФИО, дата рождения, пол') ?></th>
            <th><?= Yii::t('medadmin', 'Причина') ?></th>
            <th><?= Yii::t('medadmin', 'Найденные персоны') ?></th>
            <th><?= Yii::t('medadmin', 'Состояние') ?></th>
            <th></th>
        </tr></thead>
        <tbody>
        <?php foreach ($provider->getModels() as $r): ?>
            <?php $c = $r['card']; $st = $labels['status'][$r['status']] ?? [$r['status'], 'secondary']; ?>
            <tr>
                <td><?= Html::encode($branches[$r['branch_id']] ?? '#' . $r['branch_id']) ?><div class="small text-muted">№ <?= Html::encode((string) ($c['misMoid'] ?? $r['mis_pt_id'])) ?></div></td>
                <td><?= Html::encode(trim((string) ($c['fullname'] ?? ''))) ?: '—' ?><div class="small text-muted"><?= Html::encode(trim(($c['dob'] ?? '') . ' ' . ($c['sex'] ?? ''))) ?><?= !empty($c['isTest']) ? ' · ' . Yii::t('medadmin', 'тестовый') : '' ?></div></td>
                <?php $reasons = \common\components\mis\PatientImportIssueView::differences($r); // что не совпало — вместо общей подписи причины ?>
                <td class="small"><?= $reasons === [] ? Html::encode($labels['type'][$r['issue_type']] ?? $r['issue_type']) : '' ?><?php foreach ($reasons as $d): ?><div class="text-warning"><?= Html::encode($d) ?></div><?php endforeach; ?></td>
                <td class="small"><?= $person($r['patient_id'] !== null ? (int) $r['patient_id'] : null) ?><?= $r['conflicting_patient_id'] ? '<br>' . $person((int) $r['conflicting_patient_id']) : '' ?></td>
                <td><span class="badge text-bg-<?= $st[1] ?>"><?= Html::encode($st[0]) ?></span><div class="small text-muted"><?= Html::encode(date('d.m.Y H:i', (int) $r['updated_at'])) ?></div></td>
                <td class="text-end"><?= Html::a(Yii::t('medadmin', 'Открыть'), ['view', 'id' => $r['id']], ['class' => 'btn btn-sm btn-outline-primary']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div></div>
    <div class="mt-3"><?= LinkPager::widget(['pagination' => $provider->pagination]) ?></div>
    <?php endif; ?>
</div>
