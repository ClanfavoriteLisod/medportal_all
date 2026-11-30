<?php
// namespace frontend\modules\patient\views\auth

use yii\helpers\Html;
use yii\helpers\Url;
use common\components\web\ViewScript;

/** @var yii\web\View $this */

$this->title = Yii::t('portal', 'Вход по ссылке');
ViewScript::js($this, '@frontend/modules/patient/assets/js/auth-link.js', ['loginUrl' => Url::to(['/patient/auth/link-login'])]);
?>
<div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
        <div class="card card-form"><div class="card-body p-4">
            <h1 class="h4 mb-3"><?= Yii::t('portal', 'Вход в кабинет') ?></h1>
            <div id="link-state" class="alert alert-info"><?= Yii::t('portal', 'Входим по ссылке…') ?></div>
            <noscript><div class="alert alert-warning"><?= Yii::t('portal', 'Для входа по ссылке нужен JavaScript. Включите его или войдите по номеру телефона.') ?></div></noscript>
            <p id="link-alt" class="small mb-0" hidden><?= Html::a(Yii::t('portal', 'Войти по номеру телефона и паролю'), ['/patient/auth/login']) ?></p>
        </div></div>
    </div>
</div>
