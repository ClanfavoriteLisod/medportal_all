<?php
// namespace frontend\views\study-hold

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\StudyHold $hold ожидание разрешения исследования */
/** @var common\models\Patient $patient */

$sheet = \common\components\hold\StudyHoldView::sheetState($hold);
?>
<div class="alert alert-warning py-2 px-2 small mb-2">
    <strong><?= Yii::t('medadmin', 'Ожидает разрешения врача') ?></strong> — <?= Yii::t('medadmin', 'с {date}', ['date' => date('d.m.Y H:i', (int) $hold->created_at)]) ?>.
    <?= Yii::t('medadmin', 'Архив начнёт готовиться после разрешения; ссылка и буклет уже работают, пациент видит «Готовится».') ?>
    <div class="mt-1"><span class="badge text-bg-<?= $sheet[0] ?>"><?= Html::encode($sheet[1]) ?></span></div>
    <?php if (\frontend\components\Cabinet::can('study-hold/allow')): ?>
    <div class="mt-2">
        <?= Html::beginForm(['study-hold/allow', 'id' => $patient->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $hold->study_iuid) ?><?= Html::hiddenInput('back', 'card') ?><?= Html::submitButton(Yii::t('medadmin', 'Врач разрешил'), ['class' => 'btn btn-sm btn-outline-success', 'data-confirm' => Yii::t('medadmin', 'Врач разрешил выдачу? Архив начнёт готовиться.')]) ?><?= Html::endForm() ?>
        <?= Html::beginForm(['study-hold/skip', 'id' => $patient->id], 'post', ['class' => 'd-inline']) ?><?= Html::hiddenInput('iuid', $hold->study_iuid) ?><?= Html::hiddenInput('back', 'card') ?><?= Html::submitButton(Yii::t('medadmin', 'Не ждать'), ['class' => 'btn btn-sm btn-outline-secondary', 'data-confirm' => Yii::t('medadmin', 'Выгрузить пациенту, не дожидаясь разрешения врача?')]) ?><?= Html::endForm() ?>
    </div>
    <?php endif; ?>
</div>
