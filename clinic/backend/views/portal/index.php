<?php
// namespace backend\views\portal

use Medportal\PortalLink\Models\PortalOutbox;
use yii\bootstrap5\ActiveForm;
use yii\helpers\Html;
use common\components\web\SecretField;

/** @var yii\web\View $this */
/** @var \Medportal\PortalLink\Models\PortalServer $model */
/** @var array<string,int> $counts */
/** @var \Medportal\PortalLink\Models\PortalOutbox[] $items */

$this->title = 'Портал пациента';
$this->params['breadcrumbs'][] = $this->title;
$labels = PortalOutbox::statusLabels();
?>
<div class="portal-index">
    <h1><?= Html::encode($this->title) ?></h1>
    <p class="text-muted">
        Клиника сама отправляет на портал пациентов и подтверждённые исследования по HTTPS; запросы подписываются HMAC (секрет по сети не передаётся).
        Адрес, номер ключа и секрет возьмите на сервере портала: <code>php yii portal/clinic-key</code>. Отправляет воркер <code>portal-sender</code>
        (<code>systemctl enable --now medportal-worker@portal-sender</code>); если интернета нет, очередь стоит и ничего не теряется.
    </p>

    <?php foreach (['success', 'danger'] as $type): ?>
        <?php if (Yii::$app->session->hasFlash($type)): ?>
            <div class="alert alert-<?= $type ?>"><?= Html::encode(Yii::$app->session->getFlash($type)) ?></div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php $form = ActiveForm::begin(); ?>
    <div class="card mb-3"><div class="card-body">
        <div class="row g-3">
            <div class="col-md-6"><?= $form->field($model, 'url')->textInput(['placeholder' => 'https://portal.example.com']) ?></div>
            <div class="col-md-2"><?= $form->field($model, 'key_id')->textInput(['maxlength' => 16]) ?></div>
            <div class="col-md-4"><?= SecretField::render($this, $form, $model, 'newSecret', 'portal', 'secret') ?></div>
            <div class="col-md-3"><?= $form->field($model, 'timeout_sec')->textInput() ?></div>
            <div class="col-md-4 pt-4"><?= $form->field($model, 'active')->checkbox() ?></div>
            <div class="col-md-5 pt-4"><?= $form->field($model, 'allow_insecure')->checkbox()->hint('Только на время разработки, пока у портала нет сертификата: данные пациентов пойдут без шифрования.') ?></div>
        </div>
        <div class="row g-3 mt-1">
            <div class="col-12">
                <?= $form->field($model, 'ca_cert')->textarea(['rows' => 6, 'class' => 'form-control font-monospace small', 'placeholder' => '-----BEGIN CERTIFICATE-----'])->hint('Нужен, если у портала самоподписанный сертификат («SSL certificate problem: self-signed certificate»): клиника будет доверять именно ему, проверка подлинности не отключается. Только сертификат, не закрытый ключ. Получить: <code>openssl s_client -connect ПОРТАЛ:443 -servername ПОРТАЛ &lt;/dev/null 2&gt;/dev/null | openssl x509</code>') ?>
            </div>
            <div class="col-12"><?= $form->field($model, 'verify_host')->checkbox()->hint('Снимайте только вместе с закреплённым сертификатом, если портал открыт по IP или по имени, которого нет в сертификате.') ?></div>
        </div>
    </div></div>
    <?= Html::submitButton('Сохранить', ['class' => 'btn btn-primary']) ?>
    <?php ActiveForm::end(); ?>

    <?php if (!$model->isNewRecord): ?>
        <?= Html::beginForm(['sync-all'], 'post', ['class' => 'mt-3 d-inline-block me-2']) ?>
        <?= Html::submitButton('Передать порталу настройки, логотип и хранилища', ['class' => 'btn btn-outline-secondary', 'title' => 'Всё это задаётся в клинике; портал только показывает. Кнопка нужна после переустановки портала или если он расходится.']) ?>
        <?= Html::endForm() ?>
        <?= Html::beginForm(['test'], 'post', ['class' => 'mt-3 d-inline-block']) ?>
        <?= Html::submitButton('Проверить связь', ['class' => 'btn btn-outline-primary']) ?>
        <span class="text-muted small ms-2">Подписанный запрос ping; сначала сохраните изменения. Время на клинике и портале должно совпадать (±5 минут).</span>
        <?= Html::endForm() ?>
    <?php endif; ?>

    <h2 class="h5 mt-4">Очередь команд</h2>
    <p class="text-muted small">
        В очереди: <?= (int) $counts['queued'] ?> · отправлено: <?= (int) $counts['sent'] ?> · отклонено порталом: <?= (int) $counts['dead'] ?>.
        Команды уходят строго по порядку; отклонённые порталом как некорректные пропускаются, их можно вернуть в очередь.
    </p>
    <div class="card"><div class="card-body p-0">
        <table class="table table-sm table-striped mb-0 align-middle">
            <thead><tr><th class="ps-3">№</th><th>Команда</th><th>Объект</th><th>Статус</th><th>Попыток</th><th>Создана</th><th>Причина</th><th class="pe-3"></th></tr></thead>
            <tbody>
            <?php foreach ($items as $c): ?>
                <tr>
                    <td class="ps-3"><?= (int) $c->id ?></td>
                    <td><code><?= Html::encode($c->type) ?></code></td>
                    <td class="small"><?= Html::encode($c->entity_key ?? '—') ?></td>
                    <td><span class="badge text-bg-<?= ['queued' => 'info', 'sent' => 'success', 'dead' => 'danger'][$c->status] ?? 'secondary' ?>"><?= Html::encode($labels[$c->status] ?? $c->status) ?></span></td>
                    <td><?= (int) $c->attempts ?></td>
                    <td class="small text-nowrap"><?= Html::encode(date('d.m.Y H:i', (int) $c->created_at)) ?></td>
                    <td class="small text-danger"><?= Html::encode(\common\components\i18n\Tr::out($c->error ?? '')) ?></td>
                    <td class="pe-3"><?php if ($c->status === 'dead'): ?><?= Html::beginForm(['retry', 'id' => $c->id], 'post', ['class' => 'd-inline']) ?><?= Html::submitButton('Вернуть в очередь', ['class' => 'btn btn-sm btn-outline-primary']) ?><?= Html::endForm() ?><?php endif; ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($items === []): ?>
                <tr><td colspan="8" class="ps-3 text-muted">Команд пока нет. Они появляются, когда мед.администратор подтверждает исследование.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div></div>
</div>
