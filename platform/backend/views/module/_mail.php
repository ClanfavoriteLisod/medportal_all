<?php
// namespace backend\views\module

use common\components\mail\MailAccounts;
use common\components\mail\MailConfig;
use common\models\MailAccount;
use yii\helpers\Html;

/** Блок модуля «Почта» на его странице: откуда сейчас почта, почтовые ящики, проверочное письмо. */
/** @var yii\web\View $this */
/** @var common\modules\AppModule $module */
/** @var bool $enabled */

$source = MailAccounts::source();
$accounts = MailAccount::find()->orderBy(['is_default' => SORT_DESC, 'title' => SORT_ASC])->all();
$file = MailConfig::fileDefinitions();
$hasFile = $file['smsMailer'] !== null || is_array($file['mailer']) || $file['di'] !== null;
$settings = Yii::$app->settings;
$used = [];
foreach (['notify.mail_account' => 'письма пациентам и сотрудникам', 'sms.mail_account' => 'SMS'] as $key => $what) {
    $code = (string) $settings->get($key);
    $used[$code][] = $what;
}
?>
<div class="card mb-3" id="mail-accounts">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span class="fw-semibold">Почтовые ящики</span>
        <?= Html::a('Добавить ящик', ['/mail-account/create'], ['class' => 'btn btn-sm btn-primary']) ?>
    </div>
    <div class="card-body pb-0">
        <p class="mb-2">
            Почта сейчас берётся <?= $source === 'db' ? '<b>из ящиков ниже</b>: ящик по умолчанию — почта всего приложения' : '<b>из файла конфигурации сервера</b> (mailer / smsMailer в common/config/main-components.php)' ?>.
            Переключатель — настройка «Откуда брать настройки почты» ниже.
        </p>
        <?php if ($source === 'db' && $hasFile): ?>
            <div class="alert alert-warning small mb-2">В файле конфигурации (common/config/main-components.php) остались настройки почты: блок <code>container → singletons → MailerInterface</code>, компонент <code>smsMailer</code> или массив <code>mailer</code>. Они больше не используются — удалите их (там пароли открытым текстом); строку <code>'mailer' => \yii\mail\MailerInterface::class</code> и <code>MailerBootstrap</code> оставьте.</div>
        <?php endif; ?>
    </div>
    <div class="card-body p-0">
        <table class="table table-striped table-sm mb-0 align-middle">
            <thead><tr><th class="ps-3">Ящик</th><th>Сервер</th><th>Отправитель</th><th>Используется</th><th class="pe-3"></th></tr></thead>
            <tbody>
            <?php foreach ($accounts as $a): ?>
                <?php $where = array_merge($used[$a->code] ?? [], $a->is_default ? ($used[''] ?? []) : []); ?>
                <tr>
                    <td class="ps-3"><?= Html::encode($a->title) ?> <code class="small"><?= Html::encode($a->code) ?></code>
                        <?= $a->is_default ? '<span class="badge text-bg-primary">по умолчанию</span>' : '' ?></td>
                    <td class="small"><?= $a->transport === MailAccount::TRANSPORT_FILE ? 'в файл (runtime/mail)' : Html::encode($a->host . ($a->port ? ':' . $a->port : '') . ' · ' . $a->encryption . ($a->username !== '' ? ' · ' . $a->username : '')) ?></td>
                    <td class="small"><?= Html::encode($a->from_name !== '' ? $a->from_name . ' <' . $a->from_email . '>' : ($a->from_email ?: '—')) ?></td>
                    <td class="small"><?= $where !== [] ? Html::encode(implode(', ', $where)) : '—' ?></td>
                    <td class="pe-3 text-nowrap text-end">
                        <?= Html::beginForm(['/mail-account/test', 'id' => $a->id], 'post', ['class' => 'd-inline-flex gap-1']) ?>
                        <?= Html::input('email', 'to', '', ['class' => 'form-control form-control-sm', 'placeholder' => 'куда отправить проверку', 'style' => 'width:14rem']) ?>
                        <?= Html::submitButton('Проверить', ['class' => 'btn btn-outline-primary btn-sm']) ?>
                        <?= Html::endForm() ?>
                        <?= Html::a('Изменить', ['/mail-account/update', 'id' => $a->id], ['class' => 'btn btn-outline-secondary btn-sm']) ?>
                        <?= Html::beginForm(['/mail-account/delete', 'id' => $a->id], 'post', ['class' => 'd-inline']) ?>
                        <?= Html::submitButton('Удалить', ['class' => 'btn btn-outline-danger btn-sm', 'data-confirm' => 'Удалить ящик «' . $a->title . '»?']) ?>
                        <?= Html::endForm() ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($accounts === []): ?>
                <tr><td colspan="5" class="ps-3 text-muted">Ящиков пока нет.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>
