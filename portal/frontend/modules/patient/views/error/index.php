<?php
// namespace frontend\modules\patient\views\error

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var int $code */
/** @var string $text */

$this->title = Yii::t('portal', 'Ошибка {code}', ['code' => $code]);
?>
<div class="patient-error-index">
    <h2 class="section-title"><?= Html::encode(Yii::t('portal', 'Ошибка {code}', ['code' => $code])) ?></h2>

    <div class="empty-box">
        <p class="mb-3"><?= Html::encode($text) ?></p>
        <?= Html::a(Yii::t('portal', 'Вернуться на главную'), ['/patient/default/index'], ['class' => 'btn btn-lisod']) ?>
    </div>
</div>
