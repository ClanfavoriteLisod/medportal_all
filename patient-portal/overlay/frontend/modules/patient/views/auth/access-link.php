<?php
// namespace frontend\modules\patient\views\auth

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\PatientCabinet $cabinet */
/** @var string|null $newUrl новая ссылка (показывается один раз, сразу после создания) */

$this->title = Yii::t('portal', 'Ссылка для входа');
$fmt = Yii::$app->formatter;
?>
<div class="row justify-content-center">
    <div class="col-md-8 col-lg-7">
        <div class="card card-form"><div class="card-body p-4">
            <h1 class="h4 mb-3"><?= Yii::t('portal', 'Ссылка для входа') ?></h1>
            <p><?= Yii::t('portal', 'Ссылка открывает ваш кабинет без логина и пароля. Никому её не передавайте: у кого есть ссылка, тот видит ваши исследования и документы.') ?></p>
            <?php if ($newUrl !== null): ?>
                <div class="alert alert-warning">
                    <strong><?= Yii::t('portal', 'Ваша новая ссылка.') ?></strong><?= Yii::t('portal', ' Сохраните её сейчас — повторно она не показывается. Прежняя ссылка больше не действует.') ?>
                    <?= Html::textInput('url', $newUrl, ['class' => 'form-control mt-2 user-select-all', 'readonly' => true, 'id' => 'new-url', 'onclick' => 'this.select()']) ?>
                    <button type="button" class="btn btn-sm btn-outline-lisod mt-2" data-done="<?= Html::encode(Yii::t('portal', 'Скопировано')) ?>" onclick="var i=document.getElementById('new-url');i.select();(navigator.clipboard?navigator.clipboard.writeText(i.value):Promise.reject()).then(function(){this.textContent=this.dataset.done}.bind(this),function(){document.execCommand('copy')}.bind(this))"><?= Yii::t('portal', 'Скопировать') ?></button>
                </div>
            <?php else: ?>
                <p class="text-muted small">
                    <?php $d = static fn (?int $ts): string => Html::encode($fmt->asDatetime((int) $ts, 'php:d-m-Y H:i')); ?>
                    <?= $cabinet->link_key_hash === null
                        ? Yii::t('portal', 'Ссылка для входа ещё не выдавалась.')
                        : ($cabinet->link_last_used_at
                            ? Yii::t('portal', 'Ссылка выдана {issued}, последний вход по ней — {used}.', ['issued' => $d($cabinet->link_issued_at), 'used' => $d($cabinet->link_last_used_at)])
                            : Yii::t('portal', 'Ссылка выдана {issued}, ещё не использовалась.', ['issued' => $d($cabinet->link_issued_at)])) ?>
                </p>
            <?php endif; ?>
            <?= Html::beginForm(['/patient/auth/access-link'], 'post') ?>
            <?= Html::submitButton($cabinet->link_key_hash !== null ? Yii::t('portal', 'Создать новую ссылку') : Yii::t('portal', 'Создать ссылку'), ['class' => 'btn btn-primary', 'onclick' => $cabinet->link_key_hash !== null ? 'return confirm(' . json_encode(Yii::t('portal', 'Прежняя ссылка перестанет действовать, а открытые по ней сеансы будут закрыты. Создать новую?'), JSON_UNESCAPED_UNICODE) . ')' : null]) ?>
            <?= Html::endForm() ?>
            <p class="text-muted small mt-3 mb-0"><?= Yii::t('portal', 'Потеряли ссылку или показали её кому-то — создайте новую: старая сразу перестанет действовать.') ?></p>
        </div></div>
    </div>
</div>
