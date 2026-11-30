<?php
// namespace frontend\modules\patient\views\consent

use yii\helpers\Html;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var string $cookies */
/** @var string $terms */

$this->title = Yii::t('portal', 'Согласие на использование портала');
?>
<div class="row justify-content-center">
    <div class="col-lg-8">
        <h1 class="h4 mb-3"><?= Yii::t('portal', 'Согласие на использование портала') ?></h1>
        <p class="text-muted"><?= Yii::t('portal', 'Чтобы открыть кабинет, примите оба согласия. Их можно прочитать ниже.') ?></p>
        <?= Html::beginForm(['/patient/consent/accept'], 'post', ['id' => 'consent-form']) ?>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('portal', 'Файлы cookie') ?></h2>
            <div class="consent-text mb-3"><?= nl2br(Html::encode($cookies)) ?></div>
            <label class="form-check"><?= Html::checkbox('cookies', false, ['value' => 1, 'uncheck' => 0, 'class' => 'form-check-input consent-box']) ?> <span class="form-check-label"><?= Yii::t('portal', 'Согласен на использование файлов cookie') ?></span></label>
        </div></div>
        <div class="card mb-3"><div class="card-body">
            <h2 class="h6"><?= Yii::t('portal', 'Использование портала и передача исследований и документов в хранилище (ЕС или США)') ?></h2>
            <div class="consent-text mb-3"><?= nl2br(Html::encode($terms)) ?></div>
            <label class="form-check"><?= Html::checkbox('terms', false, ['value' => 1, 'uncheck' => 0, 'class' => 'form-check-input consent-box']) ?> <span class="form-check-label"><?= Yii::t('portal', 'Согласен на использование портала и передачу моих исследований и документов в облачное хранилище в ЕС или США') ?></span></label>
        </div></div>
        <div class="d-flex gap-2 flex-wrap">
            <?= Html::submitButton(Yii::t('portal', 'Продолжить'), ['class' => 'btn btn-lisod', 'id' => 'consent-go', 'disabled' => true]) ?>
        </div>
        <?= Html::endForm() ?>
        <?= Html::beginForm(['/patient/auth/logout'], 'post', ['class' => 'mt-2']) ?>
        <?= Html::submitButton(Yii::t('portal', 'Не согласен — выйти'), ['class' => 'btn btn-link p-0']) ?>
        <?= Html::endForm() ?>
        <div class="form-text mt-2"><?= Yii::t('portal', 'Без этих согласий пользоваться порталом невозможно. Исследования и документы можно получить у вашего администратора другим способом.') ?></div>
    </div>
</div>
<?php ViewScript::js($this, '@frontend/modules/patient/assets/js/consent.js'); ?>
