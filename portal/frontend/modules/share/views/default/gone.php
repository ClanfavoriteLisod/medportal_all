<?php
// namespace frontend\modules\share\views\default

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string $reason */

$this->title = Yii::t('portal', 'Ссылка недоступна');
?>
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
        <div class="card card-form"><div class="card-body p-4">
            <h1 class="h4 mb-3"><?= Yii::t('portal', 'Ссылка недоступна') ?></h1>
            <div class="alert alert-warning mb-0"><?= Html::encode($reason) ?></div>
        </div></div>
    </div>
</div>
