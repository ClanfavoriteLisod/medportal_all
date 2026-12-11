<?php
// namespace frontend\modules\medadmin\views\default

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\Branch[] $branches */

$this->title = Yii::t('medadmin', 'Кабинет мед.администратора');
?>
<div class="medadmin-default-index ma-page">
<div class="card"><div class="card-body">
    <h1><?= Html::encode($this->title) ?></h1>
    <p><?= Html::a(Yii::t('medadmin', 'Пациенты'), ['patient/index'], ['class' => 'btn btn-primary']) ?></p>
    <p class="text-muted"><?= Yii::t('medadmin', 'Исследования и документы появятся на следующих этапах плана.') ?></p>
    <h2 class="h5"><?= Yii::t('medadmin', 'Подразделения') ?></h2>
    <ul>
        <?php foreach ($branches as $branch): ?>
            <li>
                <?= Html::encode($branch->name) ?> (<?= $branch->is_main ? Yii::t('medadmin', 'главная') . ', ' : '' ?>
                <?= Yii::t('medadmin', 'МИС: {type}', ['type' => Html::encode($branch->misTypeLabel)]) ?><?= $branch->patient_id_prefix !== '' ? ', ' . Yii::t('medadmin', 'префикс ИД «{prefix}»', ['prefix' => Html::encode($branch->patient_id_prefix)]) : '' ?>)
            </li>
        <?php endforeach; ?>
    </ul>
</div></div>
</div>
