<?php
// namespace frontend\modules\medadmin\views\patient

use common\models\CabinetPatient;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */
/** @var array{patient:int,reason:string} $ask refused — пациент против портала, deleted — кабинет удалял сотрудник */

$flags = CabinetPatient::findOne($patient->id);
$refused = $ask['reason'] === 'refused';
?>
<div class="alert alert-warning d-flex flex-wrap align-items-center gap-2 ma-flash" role="alert">
    <div class="me-auto">
        <strong><?= Yii::t('medadmin', 'Пациенту опубликовано, а кабинета на портале нет.') ?></strong>
        <?= $refused
            ? Yii::t('medadmin', 'Пациент отмечен как «против портала», поэтому кабинет сам не создан. Снять отметку?')
            : Yii::t('medadmin', 'Кабинет удалён {date} и сам заново не создаётся. Создать кабинет заново?', ['date' => $flags?->deleted_at ? Yii::$app->formatter->asDatetime((int) $flags->deleted_at, 'php:d.m.Y H:i') : '—']) ?>
    </div>
    <?php if (\frontend\modules\medadmin\Module::can('cabinet/cabinet-register')): ?>
        <?php if ($refused): ?>
            <?= Html::beginForm(['cabinet/cabinet-refuse', 'id' => $patient->id], 'post') ?><?= Html::hiddenInput('refused', 0) ?>
            <?= Html::submitButton(Yii::t('medadmin', 'Снять отметку «против портала»'), ['class' => 'btn btn-primary btn-sm']) ?>
            <?= Html::endForm() ?>
        <?php else: ?>
            <?= Html::beginForm(['cabinet/cabinet-register', 'id' => $patient->id], 'post') ?>
            <?= Html::submitButton(Yii::t('medadmin', 'Создать кабинет заново'), ['class' => 'btn btn-primary btn-sm']) ?>
            <?= Html::endForm() ?>
        <?php endif; ?>
    <?php endif; ?>
    <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="alert"><?= Yii::t('medadmin', 'Не создавать') ?></button>
</div>
