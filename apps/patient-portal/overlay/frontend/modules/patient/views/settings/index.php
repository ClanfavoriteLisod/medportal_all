<?php
// namespace frontend\modules\patient\views\settings

use yii\helpers\Html;
use common\components\web\ViewScript;

/** @var yii\web\View $this */
/** @var common\models\Patient $patient */

$this->title = Yii::t('portal', 'Настройки');
?>
<div class="row justify-content-center">
    <div class="col-md-9 col-lg-8">
    <div class="card card-form"><div class="card-body p-4" id="notify-card" data-url="<?= Html::encode(\yii\helpers\Url::to(['/patient/settings/notify'])) ?>" data-contacts="<?= Html::encode(\yii\helpers\Url::to(['/patient/settings/contacts'])) ?>">
        <h1 class="h4 mb-2"><?= Yii::t('portal', 'Настройки') ?></h1>
            <h2 class="h6"><?= Yii::t('portal', 'Уведомления') ?></h2>
        <div class="note text-muted small mb-2"><?= Yii::t('portal', 'Клиника сообщит вам, когда появится новое исследование или документ. В сообщении нет медицинских данных.') ?></div>
        <label class="d-block mb-1"><input type="checkbox" class="js-notify" data-key="sms"<?= (int) $patient->sms_enabled ? ' checked' : '' ?>> <?= Yii::t('portal', 'SMS на телефон') ?></label>
        <label class="d-block"><input type="checkbox" class="js-notify" data-key="email"<?= (int) $patient->email_enabled ? ' checked' : '' ?>> <?= Yii::t('portal', 'Письмо на электронную почту') ?></label>
        <div class="mt-3 row g-2 align-items-end">
            <div class="col-sm-8"><label class="form-label small mb-1" for="notify-phone"><?= Yii::t('portal', 'Номер для SMS') ?></label><input type="tel" id="notify-phone" class="form-control form-control-sm js-contact" data-key="phone" maxlength="20" autocomplete="tel" placeholder="+380501234567" value="<?= Html::encode((string) $patient->notify_phone) ?>"></div>
            <div class="col-sm-4"><button type="button" class="btn btn-sm btn-lisod w-100 js-contact-save"><?= Yii::t('portal', 'Сохранить') ?></button></div>
        </div>
        <div class="note text-muted small mt-1"><?= Yii::t('portal', 'Этот номер нужен только для уведомлений; он не меняет номер, по которому вы входите в кабинет. Чтобы не получать SMS, снимите галочку или оставьте поле пустым.') ?></div>
        <div class="mt-3">
            <div class="form-label small mb-1"><?= Yii::t('portal', 'Электронная почта для писем') ?></div>
            <ul class="list-group mb-2 js-email-list"></ul>
            <div class="input-group input-group-sm">
                <input type="email" id="notify-email-add" class="form-control js-email-add" maxlength="254" autocomplete="email" placeholder="name@example.com" aria-label="<?= Html::encode(Yii::t('portal', 'Новый адрес электронной почты')) ?>">
                <button type="button" class="btn btn-outline-lisod js-email-add-btn"><?= Yii::t('portal', 'Добавить') ?></button>
            </div>
            <div class="note text-muted small mt-1"><?= Yii::t('portal', 'Письма приходят на все включённые адреса. Адрес, который клиника взяла из вашей медицинской карты, можно только выключить.') ?></div>
        </div>
        <div class="small mt-2 js-notify-state" aria-live="polite"></div>
    </div></div>
        <div class="card card-form mt-3"><div class="card-body p-4">
            <h2 class="h6"><?= Yii::t('portal', 'Вход в кабинет') ?></h2>
            <?php if ($patient->cabinet !== null && $patient->cabinet->password_hash !== null): ?>
                <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
                    <div class="flex-grow-1"><div class="fw-semibold"><?= Yii::t('portal', 'Пароль') ?></div><div class="text-muted small"><?= Yii::t('portal', 'Смените пароль для входа по номеру телефона.') ?></div></div>
                    <?= Html::a(Yii::t('portal', 'Сменить пароль'), ['/patient/auth/change-password'], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
                </div>
            <?php endif; ?>
            <div class="d-flex flex-wrap align-items-center gap-3">
                <div class="flex-grow-1"><div class="fw-semibold"><?= Yii::t('portal', 'Ссылка для входа') ?></div><div class="text-muted small"><?= Yii::t('portal', 'Вход без логина и пароля. Потеряли или показали кому-то — создайте новую.') ?></div></div>
                <?= Html::a(Yii::t('portal', 'Ссылка для входа'), ['/patient/auth/access-link'], ['class' => 'btn btn-sm btn-outline-lisod']) ?>
            </div>
        </div></div>
    </div>
</div>
<?php
ViewScript::js($this, '@frontend/modules/patient/assets/js/settings.js', [
    'emails' => $patient->emails(),
    'emailUrl' => \yii\helpers\Url::to(['/patient/settings/email-set']),
]);
