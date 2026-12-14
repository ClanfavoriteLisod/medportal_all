<?php
// namespace frontend\views\study-hold

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<int,array<string,mixed>> $waiting */
/** @var array<int,array<string,mixed>> $allowed */
/** @var bool $configured таблица врачей подключена */

$this->title = Yii::t('medadmin', 'Ожидают разрешения');
$this->params['breadcrumbs'][] = $this->title;
$canAllow = \frontend\components\Cabinet::can('study-hold/allow');
$canCard = \frontend\components\Cabinet::can('patient/view'); // врачу с одним правом study_hold.* карточка пациента может быть недоступна
$study = static function (?common\models\PatientStudyApproval $ap): string {
    if ($ap === null) {
        return '—';
    }

    return Html::encode(trim(($ap->study_datetime ? date('d.m.Y', strtotime((string) $ap->study_datetime)) : '') . ' ' . ($ap->modality ?? '') . ' ' . ($ap->description ?? '')));
};
?>
<div class="medadmin-study-hold-index ma-page">
    <div class="card ma-head mb-3"><div class="card-body">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted"><?= Yii::t('medadmin', 'Подтверждённые исследования, которые выгружаются пациенту только после разрешения врача. Ссылка и буклет у пациента уже есть, он видит «Готовится». Разрешение — галочка врача в его таблице или кнопка «Разрешаю выдачу»; мед.администратор может отметить «Врач разрешил».') ?></p>
    <?php if (!$configured): ?><p class="small text-muted mb-0"><?= Yii::t('medadmin', 'Таблица врачей не подключена: разрешение — только кнопкой.') ?></p>
    <?php else: $sheetState = \common\models\StudyHoldSheet::state(); ?>
        <p class="small mb-0 <?= $sheetState !== null && !$sheetState->ok ? 'text-danger' : 'text-muted' ?>">
            <?php if ($sheetState === null || $sheetState->read_at === null): ?><?= Yii::t('medadmin', 'Таблица врачей ещё не читалась: она читается, только пока кто-то ждёт разрешения.') ?>
            <?php elseif ($sheetState->ok): ?><?= Yii::t('medadmin', 'Таблица врачей прочитана {date}: строк {n}.', ['date' => date('d.m.Y H:i', (int) $sheetState->read_at), 'n' => (int) $sheetState->rows]) ?>
            <?php else: ?><?= Yii::t('medadmin', 'Таблица врачей не прочитана {date}: {error}', ['date' => date('d.m.Y H:i', (int) $sheetState->read_at), 'error' => (string) $sheetState->error]) ?><?php endif; ?>
        </p>
    <?php endif; ?>
    </div></div>

    <?php if (Yii::$app->session->hasFlash('danger')): ?>
        <div class="alert alert-danger ma-flash" role="alert"><?= Html::encode(Yii::$app->session->getFlash('danger')) ?></div>
    <?php endif; ?>

    <div class="card mb-3"><div class="card-body p-0">
        <table class="table table-sm mb-0 align-middle">
            <thead><tr><th class="ps-3"><?= Yii::t('medadmin', 'Пациент') ?></th><th><?= Yii::t('medadmin', 'Исследование') ?></th><th><?= Yii::t('medadmin', 'Ждёт с') ?></th><th><?= Yii::t('medadmin', 'Таблица врачей') ?></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($waiting as $r): $h = $r['hold']; ?>
                <tr class="<?= $r['long'] ? 'table-warning' : '' ?>">
                    <td class="ps-3"><?= $canCard ? Html::a(Html::encode($r['patient']), ['patient/view', 'id' => $h->patient_id]) : Html::encode($r['patient']) ?></td>
                    <td class="small"><?= $study($r['study']) ?></td>
                    <td class="text-nowrap"><?= Html::encode(date('d.m.Y H:i', (int) $h->created_at)) ?><?php if ($r['long']): ?> <span class="badge text-bg-warning"><?= Yii::t('medadmin', 'долго') ?></span><?php endif; ?></td>
                    <td><span class="badge text-bg-<?= $r['sheet'][0] ?>"><?= Html::encode($r['sheet'][1]) ?></span></td>
                    <td class="text-end pe-3 text-nowrap">
                        <?php if (\frontend\components\Cabinet::can('study-hold/doctor')): ?><?= Html::beginForm(['study-hold/doctor', 'id' => $h->patient_id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $h->study_iuid) ?><?= Html::submitButton(Yii::t('medadmin', 'Разрешаю выдачу'), ['class' => 'btn btn-sm btn-success', 'data-confirm' => Yii::t('medadmin', 'Разрешить выдачу исследования пациенту? Архив начнёт готовиться и будет выгружен пациенту.')]) ?><?= Html::endForm() ?><?php endif; ?>
                        <?php if ($canAllow): ?>
                            <?= Html::beginForm(['allow', 'id' => $h->patient_id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $h->study_iuid) ?><?= Html::submitButton(Yii::t('medadmin', 'Врач разрешил'), ['class' => 'btn btn-sm btn-outline-success', 'data-confirm' => Yii::t('medadmin', 'Врач разрешил выдачу? Архив начнёт готовиться.')]) ?><?= Html::endForm() ?>
                            <?= Html::beginForm(['skip', 'id' => $h->patient_id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $h->study_iuid) ?><?= Html::submitButton(Yii::t('medadmin', 'Не ждать'), ['class' => 'btn btn-sm btn-outline-secondary', 'data-confirm' => Yii::t('medadmin', 'Выгрузить пациенту, не дожидаясь разрешения врача?')]) ?><?= Html::endForm() ?>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($waiting === []): ?><tr><td colspan="5" class="ps-3 text-muted py-3"><?= Yii::t('medadmin', 'Никто не ждёт разрешения.') ?></td></tr><?php endif; ?>
            </tbody>
        </table>
    </div></div>

    <?php if ($allowed !== []): ?>
    <h2 class="h6 text-muted"><?= Yii::t('medadmin', 'Разрешены за последние {n} дней', ['n' => \common\components\hold\StudyHoldView::RECENT_DAYS]) ?></h2>
    <div class="card"><div class="card-body p-0">
        <table class="table table-sm table-striped mb-0 align-middle">
            <thead><tr><th class="ps-3"><?= Yii::t('medadmin', 'Пациент') ?></th><th><?= Yii::t('medadmin', 'Исследование') ?></th><th><?= Yii::t('medadmin', 'Разрешено') ?></th><th><?= Yii::t('medadmin', 'Кем') ?></th></tr></thead>
            <tbody>
            <?php foreach ($allowed as $r): $h = $r['hold']; ?>
                <tr>
                    <td class="ps-3"><?= $canCard ? Html::a(Html::encode($r['patient']), ['patient/view', 'id' => $h->patient_id]) : Html::encode($r['patient']) ?></td>
                    <td class="small"><?= $study($r['study']) ?></td>
                    <td class="text-nowrap"><?= Html::encode(date('d.m.Y H:i', (int) $h->allowed_at)) ?></td>
                    <td class="small"><?= Html::encode($r['by']) ?><?php if ($h->unchecked_at !== null): ?> <span class="badge text-bg-warning"><?= Yii::t('medadmin', 'галочку сняли {date}', ['date' => date('d.m.Y H:i', (int) $h->unchecked_at)]) ?></span><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div></div>
    <?php endif; ?>
</div>
