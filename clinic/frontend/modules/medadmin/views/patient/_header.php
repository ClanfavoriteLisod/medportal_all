<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var array<int,common\models\Branch> $branches */
/** @var common\models\Patient $patient */
/** @var common\models\PatientMisCard|null $primaryCard первичная карточка */
?>
    <div class="card pv-header mb-3" id="pv-header"><div class="card-body">
        <h1><?= Html::encode($this->title) ?></h1>
        <div class="pv-chips">
            <span class="pv-chip"><span class="pv-chip-k"><?= Yii::t('medadmin', 'MOID') ?></span> <code><?= Html::encode($patient->moid) ?></code></span>
            <?php if ($patient->dob): ?><span class="pv-chip"><span class="pv-chip-k"><?= Yii::t('medadmin', 'Рождение') ?></span> <?= Html::encode(preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) $patient->dob, $dm) ? $dm[3] . '.' . $dm[2] . '.' . $dm[1] : $patient->dob) ?></span><?php endif; ?>
            <?php if ($patient->sex): ?><span class="pv-chip"><span class="pv-chip-k"><?= Yii::t('medadmin', 'Пол') ?></span> <?= Html::encode($patient->sex) ?></span><?php endif; ?>
            <?php if ($primaryCard !== null): ?><span class="pv-chip"><span class="pv-chip-k"><?= Yii::t('medadmin', 'Первичный') ?></span> <?= Html::encode($branches[$primaryCard->branch_id]->name ?? '#' . $primaryCard->branch_id) ?></span><?php endif; ?>
            <span class="pv-chip"><span class="pv-chip-k"><?= Yii::t('medadmin', 'Карточек МИС') ?></span> <?= count($patient->cards) ?></span>
            <span class="pv-chip"><span class="pv-chip-k"><?= Yii::t('medadmin', 'Портал') ?></span> <?= $patient->cabinet === null ? Yii::t('medadmin', 'не зарегистрирован') : ($patient->cabinet->isActive() ? '<span class="text-success">' . Yii::t('medadmin', 'зарегистрирован') . '</span>' : '<span class="text-danger">' . Yii::t('medadmin', 'кабинет закрыт') . '</span>') ?></span>
            <?php if ($patient->is_deceased): ?><span class="pv-chip"><?= Yii::t('medadmin', 'умер') ?></span><?php endif; ?>
            <?php if ($patient->is_test): ?><span class="pv-chip"><?= Yii::t('medadmin', 'тестовый') ?></span><?php endif; ?>
        </div>
    </div></div>
