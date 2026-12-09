<?php
// namespace frontend\modules\medadmin\views\patient

use common\components\sync\AccessKey;
use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\PatientCabinet|null $cab кабинет пациента */
/** @var string|null $linkKey ключ входа по ссылке */
/** @var common\models\Patient $patient */
/** @var common\models\PortalServer|null $portal сервер портала */
/** @var int|null $lockedUntil до какого времени вход пациента заблокирован (null — не заблокирован) */
$tempPassword = $cab->tempPassword();
$linkUrl = $linkKey !== null && $portal !== null ? AccessKey::url((string) $portal->url, $linkKey) : null;
?>
    <div class="col-xl-4 col-md-12"><div class="pv-sub d-flex flex-column h-100">
        <div class="pv-cap"><?= Yii::t('medadmin', 'Доступ пациента') ?></div>
        <div class="pv-cred">
            <div class="pv-cred-title"><?= Yii::t('medadmin', 'Пароль') ?></div>
            <div class="pv-cred-val"><?= $tempPassword !== null ? '<code class="user-select-all">' . Html::encode($tempPassword) . '</code>' : '<span class="text-muted">' . ($cab->password_changed_at ? Yii::t('medadmin', 'пациент изменил пароль') : Yii::t('medadmin', 'не выдавался')) . '</span>' ?></div>
            <div class="pv-foot">
                <?php if (\frontend\modules\medadmin\Module::can('cabinet/portal-password')): ?>
                <?= Html::beginForm(['cabinet/portal-password', 'id' => $patient->id], 'post') ?>
                <?= Html::submitButton(Yii::t('medadmin', 'Выдать новый пароль'), ['class' => 'btn btn-outline-secondary btn-sm', 'disabled' => !$cab->phone, 'title' => $cab->phone ? null : Yii::t('medadmin', 'Сначала внесите телефон для входа'), 'data-confirm' => Yii::t('medadmin', 'Выдать новый временный пароль? Прежний перестанет работать.')]) ?>
                <?= Html::endForm() ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="pv-cred">
            <div class="pv-cred-title"><?= Yii::t('medadmin', 'Ссылка') ?></div>
            <div class="pv-cred-body">
                <div class="pv-cred-main pv-cred-val"><?= $linkUrl !== null ? '<code class="small user-select-all">' . Html::encode($linkUrl) . '</code>' : '<span class="text-muted">' . ($cab->link_at ? Yii::t('medadmin', 'ключ клинике неизвестен') : Yii::t('medadmin', 'не выдана')) . '</span>' ?></div>
                <?php if ($linkUrl !== null): ?>
                    <div class="pv-qr" data-qr="<?= Html::encode($linkUrl) ?>" data-label="<?= Html::encode(Yii::t('medadmin', 'QR-код ссылки для входа')) ?>" title="<?= Html::encode(Yii::t('medadmin', 'QR-код ссылки для входа')) ?>"></div>
                <?php endif; ?>
            </div>
            <?php if ($linkUrl !== null): ?>
                <div class="form-text"><?= Yii::t('medadmin', 'QR-код ссылки для входа') ?>: <?= Yii::t('medadmin', 'наведите камеру телефона — пациент войдёт без пароля') ?></div>
                <?php \common\components\web\ViewScript::js($this, '@frontend/modules/medadmin/assets/js/patient-qr.js'); ?>
            <?php endif; ?>
            <div class="pv-foot">
                <?php if (\frontend\modules\medadmin\Module::can('cabinet/portal-link')): ?>
                <?= Html::beginForm(['cabinet/portal-link', 'id' => $patient->id], 'post') ?>
                <?= Html::submitButton(Yii::t('medadmin', 'Выдать новую ссылку для входа на портал'), ['class' => 'btn btn-outline-secondary btn-sm', 'data-confirm' => $cab->link_at ? Yii::t('medadmin', 'Прежняя ссылка пациента перестанет действовать, открытые по ней сеансы закроются. Выдать новую?') : Yii::t('medadmin', 'Выдать ссылку для входа на портал?')]) ?>
                <?= Html::endForm() ?>
                <?php endif; ?>
            </div>
        </div>
        <div class="pv-foot pv-foot-line">
            <?php if ($linkUrl !== null || $tempPassword !== null): ?>
                <?php if (\frontend\modules\medadmin\Module::can('cabinet/portal-booklet')): ?><?= Html::a(Yii::t('medadmin', 'Печать буклета'), ['cabinet/portal-booklet', 'id' => $patient->id], ['class' => 'btn btn-outline-primary btn-sm', 'data-booklet' => '1', 'data-mail' => \yii\helpers\Url::to(['cabinet/portal-booklet-email', 'id' => $patient->id]), 'title' => Yii::t('medadmin', 'Листок для пациента: логотип, QR-код и ссылка входа, логин и пароль; язык выбирается на странице предпросмотра')]) ?><?php endif; ?>
            <?php else: ?>
                <?= Html::button(Yii::t('medadmin', 'Печать буклета'), ['class' => 'btn btn-outline-primary btn-sm', 'disabled' => true, 'title' => Yii::t('medadmin', 'Сначала выдайте пароль или ссылку')]) ?>
            <?php endif; ?>
            <?php // кнопки модулей-плагинов (точка cabinet.portal-tool), напр. «Инструкция»
            foreach (\common\modules\ModuleRegistry::extensions(\common\components\cabinet\CabinetPortalTool::POINT) as $ext) {
                if ($ext['enabled'] && is_subclass_of($ext['class'], \common\components\cabinet\CabinetPortalTool::class)) {
                    echo (new $ext['class']())->render($this, $patient);
                }
            } ?>
        </div>
        <?php if ($lockedUntil !== null): ?>
            <div class="alert alert-warning py-2 small mb-0 mt-3">
                <?= Yii::t('medadmin', 'Вход пациента заблокирован до {time} после неудачных попыток.', ['time' => '<strong>' . Html::encode(date('H:i', $lockedUntil)) . '</strong>']) ?>
                <?php if (\frontend\modules\medadmin\Module::can('cabinet/portal-unlock')): ?>
                <?= Html::beginForm(['cabinet/portal-unlock', 'id' => $patient->id], 'post', ['class' => 'mt-2']) ?>
                <?= Html::submitButton(Yii::t('medadmin', 'Снять блокировку входа'), ['class' => 'btn btn-warning btn-sm', 'title' => Yii::t('medadmin', 'Снимает блокировку входа после неудачных попыток')]) ?>
                <?= Html::endForm() ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div></div>
