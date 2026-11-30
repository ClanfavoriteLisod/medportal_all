<?php
// namespace frontend\modules\patient\views\auth

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var bool $forced */
/** @var string[] $errors */

$this->title = Yii::t('portal', 'Смена пароля');
?>
<div class="row justify-content-center">
    <div class="col-md-6 col-lg-5">
        <div class="card"><div class="card-body p-4">
            <h1 class="h4 mb-3"><?= Yii::t('portal', 'Смена пароля') ?></h1>
            <?php if ($forced): ?>
                <div class="alert alert-info"><?= Yii::t('portal', 'Это ваш первый вход (или пароль был сброшен). Задайте собственный пароль, чтобы продолжить.') ?></div>
            <?php endif; ?>
            <?php if ($errors): ?>
                <div class="alert alert-danger mb-3"><ul class="mb-0"><?php foreach ($errors as $e): ?><li><?= Html::encode($e) ?></li><?php endforeach; ?></ul></div>
            <?php endif; ?>
            <?= Html::beginForm(['/patient/auth/change-password'], 'post') ?>
            <?php if (!$forced): ?>
                <div class="mb-3">
                    <label class="form-label" for="current"><?= Yii::t('portal', 'Текущий пароль') ?></label>
                    <?= Html::passwordInput('current', '', ['id' => 'current', 'class' => 'form-control', 'autocomplete' => 'current-password', 'maxlength' => 200]) ?>
                </div>
            <?php endif; ?>
            <div class="mb-3">
                <label class="form-label" for="new"><?= Yii::t('portal', 'Новый пароль') ?></label>
                <?= Html::passwordInput('new', '', ['id' => 'new', 'class' => 'form-control', 'autocomplete' => 'new-password', 'maxlength' => 200]) ?>
                <div class="form-text"><?= Yii::t('portal', 'Не менее 8 символов, буквы и цифры.') ?></div>
            </div>
            <div class="mb-3">
                <label class="form-label" for="again"><?= Yii::t('portal', 'Повторите новый пароль') ?></label>
                <?= Html::passwordInput('again', '', ['id' => 'again', 'class' => 'form-control', 'autocomplete' => 'new-password', 'maxlength' => 200]) ?>
            </div>
            <?= Html::submitButton(Yii::t('portal', 'Сохранить пароль'), ['class' => 'btn btn-primary w-100']) ?>
            <?= Html::endForm() ?>
        </div></div>
    </div>
</div>
