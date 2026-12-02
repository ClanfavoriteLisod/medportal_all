<?php
// namespace frontend\modules\medadmin\views\patient

use yii\helpers\Html;

/** @var yii\web\View $this */
/** @var common\models\PatientCabinet|null $cab кабинет пациента */
/** @var common\models\Patient $patient */
?>
        <div class="col-xl-4 col-md-6"><div class="pv-sub d-flex flex-column h-100">
        <div class="pv-cap"><?= Yii::t('medadmin', 'Контакты и уведомления') ?></div>
        <?php if (\frontend\modules\medadmin\Module::can('cabinet/contacts-save')): ?>
        <?= Html::beginForm(['cabinet/contacts-save', 'id' => $patient->id], 'post') ?>
            <label class="form-label"><?= Yii::t('medadmin', 'Телефон для входа') ?></label>
            <?= Html::textInput('phone', $cab->phone, ['class' => 'form-control form-control-sm mb-2', 'autocomplete' => 'off']) ?>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Это логин для входа по паролю и привязка кабинета; SMS на него не отправляются (номер для SMS — ниже). Один номер может быть в нескольких кабинетах (семья).') ?></div>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Если пароль ещё не выдавался, он создаётся автоматически при сохранении номера.') ?></div>
            <label class="form-label"><?= Yii::t('medadmin', 'Телефон для SMS') ?></label>
            <?= Html::textInput('notify_phone', $cab->notify_phone, ['class' => 'form-control form-control-sm mb-2', 'autocomplete' => 'off']) ?>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Отдельный номер только для уведомлений; его также может указать сам пациент на портале.') ?></div>
            <label class="form-label"><?= Yii::t('medadmin', 'E-mail') ?></label>
            <?= Html::input('email', 'notify_email', $cab->notify_email, ['class' => 'form-control form-control-sm mb-2', 'maxlength' => 254, 'autocomplete' => 'off']) ?>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Адрес только для уведомлений (не логин); пациент видит его на портале и может изменить сам.') ?></div>
            <div class="form-check"><?= Html::checkbox('sms_enabled', (bool) $patient->sms_enabled, ['class' => 'form-check-input', 'id' => 'f-sms']) ?><label class="form-check-label" for="f-sms"><?= Yii::t('medadmin', 'Отправлять пациенту SMS («исследование готово», «новый документ»)') ?></label></div>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Индивидуальный выключатель; SMS отправляются, если включён и общий (Настройки системы → SMS), и указан номер для SMS.') ?></div>
            <div class="form-check"><?= Html::checkbox('email_enabled', (bool) $patient->email_enabled, ['class' => 'form-check-input', 'id' => 'f-em']) ?><label class="form-check-label" for="f-em"><?= Yii::t('medadmin', 'Отправлять пациенту email («исследование готово», «новый документ»)') ?></label></div>
            <div class="form-text"><?= Yii::t('medadmin', 'Индивидуальный выключатель; письма отправляются, если включён и общий (Настройки системы → Email), и в кабинете указан адрес.') ?></div>
            <div class="pv-foot"><?= Html::submitButton(Yii::t('medadmin', 'Сохранить'), ['class' => 'btn btn-sm btn-primary']) ?></div>
        <?= Html::endForm() ?>
        <?php endif; ?>
    </div></div>
