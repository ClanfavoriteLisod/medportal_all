<?php
// namespace frontend\modules\share\views\default

use yii\helpers\Url;
use common\components\web\ViewScript;

/** @var yii\web\View $this */

$this->title = Yii::t('portal', 'Исследование по ссылке');
ViewScript::js($this, '@frontend/modules/share/assets/js/open.js', ['exchangeUrl' => Url::to(['/share/default/exchange'])]);
?>
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-6">
        <div class="card card-form"><div class="card-body p-4">
            <h1 class="h4 mb-3"><?= Yii::t('portal', 'Исследование по ссылке') ?></h1>
            <div id="share-state" class="alert alert-info"><?= Yii::t('portal', 'Открываем…') ?></div>
            <noscript><div class="alert alert-warning"><?= Yii::t('portal', 'Для открытия ссылки нужен JavaScript. Включите его в браузере.') ?></div></noscript>
        </div></div>
    </div>
</div>
