<?php
// namespace frontend\modules\medadmin\views\patient

use common\components\retention\RetentionPolicy;
use common\components\retention\RetentionService;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $kind archive | document | video */
/** @var common\models\StudyArchive|common\models\PatientDocument|common\models\VideoRecord $item */
/** @var string $return куда вернуться после действия: patient:<id> или index:<фильтр> */

$hideDays = (int) Yii::$app->settings->get('storage.hide_days');
$extendDays = (int) Yii::$app->settings->get('storage.extend_days');
$label = RetentionPolicy::label(RetentionService::item($item), time(), $hideDays);
$hidden = $item->retention_state === RetentionPolicy::STATE_HIDDEN;
$hid = static fn (string $mode) => Html::hiddenInput('kind', $kind) . Html::hiddenInput('id', $item->id) . Html::hiddenInput('mode', $mode) . Html::hiddenInput('return', $return);
?>
<div class="small <?= $hidden ? 'text-warning' : 'text-muted' ?>"><?= Yii::t('medadmin', 'Срок:') ?> <?= Html::encode($label) ?><?= (int) $item->open_count > 0 ? ' · ' . match ($kind) { 'archive' => Yii::t('medadmin', 'скачано пациентом: {n}', ['n' => (int) $item->open_count]), 'video' => Yii::t('medadmin', 'смотрел или скачивал пациент: {n}', ['n' => (int) $item->open_count]), default => Yii::t('medadmin', 'открыто пациентом: {n}', ['n' => (int) $item->open_count]) } : '' ?></div>
<details class="small">
    <summary class="text-muted"><?= Yii::t('medadmin', 'управление сроком') ?></summary>
    <div class="d-flex flex-wrap gap-1 align-items-center mt-1">
        <?php if ($hidden): ?>
            <?php if (\frontend\modules\medadmin\Module::can('retention/set-expiry')): ?><?= Html::beginForm(['retention/set-expiry'], 'post', ['class' => 'd-inline']) ?><?= $hid('restore') ?><?= Html::submitButton(Yii::t('medadmin', 'Вернуть пациенту'), ['class' => 'btn btn-sm btn-outline-success']) ?><?= Html::endForm() ?><?php endif; ?>
        <?php else: ?>
            <?php if (\frontend\modules\medadmin\Module::can('retention/set-expiry')): ?>
            <?= Html::beginForm(['retention/set-expiry'], 'post', ['class' => 'd-inline-flex gap-1']) ?><?= $hid('extend') ?>
            <?= Html::input('number', 'value', (string) $extendDays, ['class' => 'form-control form-control-sm', 'style' => 'width:5rem', 'min' => 1, 'max' => 3650]) ?>
            <?= Html::submitButton(Yii::t('medadmin', 'Продлить на дней'), ['class' => 'btn btn-sm btn-outline-primary text-nowrap']) ?><?= Html::endForm() ?>
            <?php endif; ?>
            <?php if (\frontend\modules\medadmin\Module::can('retention/set-expiry')): ?>
            <?= Html::beginForm(['retention/set-expiry'], 'post', ['class' => 'd-inline-flex gap-1']) ?><?= $hid('date') ?>
            <?= Html::input('date', 'value', date('Y-m-d', time() + 86400 * max(1, $extendDays)), ['class' => 'form-control form-control-sm', 'style' => 'width:9rem', 'min' => date('Y-m-d', time() + 86400), 'required' => true]) ?>
            <?= Html::submitButton(Yii::t('medadmin', 'Задать дату'), ['class' => 'btn btn-sm btn-outline-primary text-nowrap']) ?><?= Html::endForm() ?>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</details>
