<?php
// namespace frontend\modules\patient\views\auth

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var string|null $error */
/** @var string $phone */

$this->title = Yii::t('portal', 'Вход в кабинет пациента');
?>
<div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
        <div class="card card-form"><div class="card-body p-4">
            <h1 class="h4 mb-3"><?= Yii::t('portal', 'Вход в кабинет') ?></h1>
            <?php if ($error): ?><div class="alert alert-danger"><?= Html::encode($error) ?></div><?php endif; ?>
            <?= Html::beginForm(['/patient/auth/login'], 'post', ['autocomplete' => 'on']) ?>
            <div class="mb-3">
                <label class="form-label" for="phone"><?= Yii::t('portal', 'Номер телефона') ?></label>
                <div class="input-group"><span class="input-group-text">+380</span>
                <?= Html::textInput('phone', $phone, ['id' => 'phone', 'class' => 'form-control', 'placeholder' => '501234567', 'inputmode' => 'numeric', 'autocomplete' => 'username', 'autofocus' => true, 'maxlength' => 13, 'data-phone-ua' => true]) ?>
                </div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="password"><?= Yii::t('portal', 'Пароль') ?></label>
                <?= Html::passwordInput('password', '', ['id' => 'password', 'class' => 'form-control', 'autocomplete' => 'current-password', 'maxlength' => 200]) ?>
            </div>
            <?= Html::submitButton(Yii::t('portal', 'Войти'), ['class' => 'btn btn-primary w-100']) ?>
            <?= Html::endForm() ?>
            <?php \common\components\web\ViewScript::js($this, '@frontend/modules/patient/assets/js/phone-input.js'); ?>
            <p class="text-muted small mt-3 mb-0"><?= Yii::t('portal', 'Если клиника прислала вам ссылку для входа — просто откройте её, вводить ничего не нужно. Пароль выдаёт администратор клиники. Забыли пароль — обратитесь в клинику, вам выдадут новый.') ?></p>
            <?php if (class_exists(\frontend\modules\patient\controllers\GuideController::class) && \frontend\modules\patient\controllers\GuideController::available()): ?>
                <p class="small mt-2 mb-0"><?= Html::a(Yii::t('portal', 'Пошаговая инструкция: как войти, скачать исследование, отправить документ'), ['/patient/guide/index']) ?></p>
            <?php endif; ?>
        </div></div>
    </div>
</div>
