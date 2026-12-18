<?php
// namespace frontend\views\patient

use common\components\portal\PhoneNumber;
use common\models\PatientCabinet;
use yii\helpers\Html;
use yii\helpers\Url;

/** @var yii\web\View $this */
/** @var common\models\PatientCabinet|null $cab кабинет пациента */
/** @var common\models\Patient $patient */
?>
        <div class="col-xl-4 col-md-6"><div class="pv-sub d-flex flex-column h-100">
        <div class="pv-cap"><?= Yii::t('medadmin', 'Контакты и уведомления') ?></div>
        <?php if (\frontend\components\Cabinet::can('cabinet/contacts-save')): ?>
        <?= Html::beginForm(['cabinet/contacts-save', 'id' => $patient->id], 'post') ?>
            <?php // Enter в поле — «Сохранить», а не первая кнопка «убрать адрес» ниже: браузер берёт первую кнопку формы ?>
            <button type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden"></button>
            <label class="form-label"><?= Yii::t('medadmin', 'Телефон для входа') ?></label>
            <div class="input-group input-group-sm mb-1"><span class="input-group-text">+380</span>
                <?= Html::input('tel', 'phone', PhoneNumber::toLocal($cab->phone), ['class' => 'form-control', 'autocomplete' => 'off', 'inputmode' => 'numeric', 'placeholder' => '501234567', 'maxlength' => 13, 'data-phone-ua' => true]) ?></div>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Только номер Украины: код +380 уже стоит, введите 9 цифр (например, 501234567).') ?></div>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Это логин для входа по паролю и привязка кабинета; SMS на него не отправляются (номер для SMS — ниже). Один номер может быть в нескольких кабинетах (семья).') ?></div>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Если пароль ещё не выдавался, он создаётся автоматически при сохранении номера.') ?></div>
            <label class="form-label"><?= Yii::t('medadmin', 'Телефон для SMS') ?></label>
            <div class="input-group input-group-sm mb-1"><span class="input-group-text">+380</span>
                <?= Html::input('tel', 'notify_phone', PhoneNumber::toLocal($cab->notify_phone), ['class' => 'form-control', 'autocomplete' => 'off', 'inputmode' => 'numeric', 'placeholder' => '501234567', 'maxlength' => 13, 'data-phone-ua' => true]) ?></div>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Только номер Украины: код +380 уже стоит, введите 9 цифр (например, 501234567).') ?></div>
            <?php \common\components\web\ViewScript::js($this, '@frontend/assets/js/phone-input.js'); ?>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Отдельный номер только для уведомлений; его также может указать сам пациент на портале.') ?></div>
            <label class="form-label"><?= Yii::t('medadmin', 'E-mail для писем') ?></label>
            <?= Html::hiddenInput('emails_form', 1) ?>
            <?php $misFrom = null; ?>
            <?php \common\components\web\ViewScript::js($this, '@frontend/assets/js/email-switch.js', ['yes' => Yii::t('medadmin', 'да'), 'no' => Yii::t('medadmin', 'нет'), 'url' => Url::to(['cabinet/email-set', 'id' => $patient->id])]); ?>
            <div class="table-responsive mb-2"><table class="table table-sm align-middle mb-0 border">
                <?php if ($cab->emails() !== []): ?>
                <thead class="small text-muted"><tr>
                    <th class="fw-normal"><?= Yii::t('medadmin', 'Адрес') ?></th>
                    <th class="fw-normal text-center text-nowrap" style="width:1%"><?= Yii::t('medadmin', 'Присылать письма') ?></th>
                    <th style="width:1%"></th>
                </tr></thead>
                <?php endif; ?>
                <tbody>
            <?php foreach ($cab->emails() as $i => $row):
                if ($row['src'] === PatientCabinet::EMAIL_MIS) {
                    $from = $row['from'] ?? (($misFrom ??= \common\components\cabinet\CabinetEmails::misEmailSources($patient))[$row['email']] ?? null);
                    $badge = $from !== null && $from !== '' ? Yii::t('medadmin', 'МИС: {name}', ['name' => $from]) : Yii::t('medadmin', 'МИС');
                } else {
                    $badge = $row['src'] === PatientCabinet::EMAIL_PORTAL ? Yii::t('medadmin', 'указал пациент на портале') : null;
                } ?>
                <tr class="<?= $row['on'] ? '' : 'text-muted' ?>">
                    <td class="text-break">
                        <label for="f-em-<?= $i ?>" class="d-block mb-0"><?= Html::encode($row['email']) ?></label>
                        <?php if ($badge !== null): ?><span class="badge rounded-pill text-bg-secondary fw-normal"><?= Html::encode($badge) ?></span><?php endif; ?>
                        <?php if (\common\components\email\EmailRecipientRule::isStaff($row['email'])): ?><span class="badge rounded-pill text-bg-warning fw-normal" title="<?= Html::encode(Yii::t('medadmin', 'Адрес на домене клиники: пациенту на портале не показывается; письма на него — только если у пациента нет отмеченных личных адресов.')) ?>"><?= Yii::t('medadmin', 'email сотрудника') ?></span><?php endif; ?>
                    </td>
                    <td class="text-center">
                        <div class="form-check form-switch d-inline-block mb-0" title="<?= Html::encode(Yii::t('medadmin', 'Присылать письма на этот адрес')) ?>">
                            <?= Html::checkbox('emails_on[]', $row['on'], ['value' => $row['email'], 'class' => 'form-check-input', 'role' => 'switch', 'id' => 'f-em-' . $i, 'style' => 'transform:scale(1.3)']) ?>
                        </div>
                        <div class="small <?= $row['on'] ? 'text-success' : 'text-muted' ?>" data-em-state><?= $row['on'] ? Yii::t('medadmin', 'да') : Yii::t('medadmin', 'нет') ?></div>
                    </td>
                    <td class="text-end">
                        <?= Html::submitButton(Yii::t('medadmin', 'Убрать'), ['name' => 'email_remove', 'value' => $row['email'], 'class' => 'btn btn-outline-danger btn-sm py-0', 'title' => Yii::t('medadmin', 'Убрать адрес'), 'data-em-remove' => Yii::t('medadmin', 'Убрать адрес {email}?', ['email' => $row['email']])]) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
                </tbody>
                <tfoot><tr><td colspan="3" class="border-top-0">
                <div class="input-group input-group-sm mb-0">
                    <?= Html::input('email', 'email_add', '', ['class' => 'form-control', 'maxlength' => 1000, 'autocomplete' => 'off', 'multiple' => true, 'placeholder' => Yii::t('medadmin', 'новый адрес, например name@example.com')]) ?>
                    <?= Html::submitButton(Yii::t('medadmin', 'Добавить'), ['class' => 'btn btn-outline-primary', 'name' => 'email_add_btn', 'value' => 1]) ?>
                    <?= Html::submitButton(Yii::t('medadmin', 'Из МИС'), ['class' => 'btn btn-outline-secondary text-nowrap', 'formaction' => Url::to(['cabinet/email-mis', 'id' => $patient->id]), 'formnovalidate' => true, 'title' => Yii::t('medadmin', 'Подтянуть адреса из карточек МИС пациента (новые добавятся отмеченными)')]) ?>
                </div>
                </td></tr></tfoot>
            </table></div>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Письма уходят на адреса с «Присылать письма: да» (это не логин). Весь список пациент видит на портале: может добавить свой адрес, выключить или убрать адрес (адрес из МИС — только выключить). Отметка и «Убрать» сохраняются сразу.') ?></div>
            <div class="form-check"><?= Html::checkbox('sms_enabled', (bool) $patient->sms_enabled, ['class' => 'form-check-input', 'id' => 'f-sms']) ?><label class="form-check-label" for="f-sms"><?= Yii::t('medadmin', 'Отправлять пациенту SMS («исследование готово», «новый документ»)') ?></label></div>
            <div class="form-text mb-2"><?= Yii::t('medadmin', 'Индивидуальный выключатель; SMS отправляются, если включён и общий (Настройки системы → SMS), и указан номер для SMS.') ?></div>
            <div class="pv-foot"><?= Html::submitButton(Yii::t('medadmin', 'Сохранить'), ['class' => 'btn btn-sm btn-primary']) ?></div>
        <?= Html::endForm() ?>
        <?php endif; ?>
    </div></div>
